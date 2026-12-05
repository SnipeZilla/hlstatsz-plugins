using System.Text.Json.Serialization;
using Microsoft.Extensions.Logging;
using CounterStrikeSharp.API;
using CounterStrikeSharp.API.Core;
using CounterStrikeSharp.API.Modules.Commands;
using CounterStrikeSharp.API.Modules.Cvars;
using CounterStrikeSharp.API.Modules.Timers;
using CounterStrikeSharp.API.Modules.Utils;

namespace HLstatsZMatch;

/*
 * HLstatsZ Match for CounterStrikeSharp: what a Counter-Strike 2 server does while the HLstatsZ daemon runs a match
 * on it.
 */

public class MatchConfig : IBasePluginConfig
{
    // Players who are not in the match can watch it (false: they are kicked)
    [JsonPropertyName("Spectators")] public bool Spectators { get; set; } = true;
    // The server is named after the match while it lasts
    [JsonPropertyName("Hostname")] public bool Hostname { get; set; } = true;
    // Seconds without news of the daemon before the match is given up (90 at least: it sends the match every minute)
    [JsonPropertyName("TimeoutSeconds")] public int TimeoutSeconds { get; set; } = 180;
    public int Version { get; set; } = 1;
}

public class HLstatsZMatchPlugin : BasePlugin, IPluginConfig<MatchConfig>
{
    public override string ModuleName => "HLstatsZ Match";
    public override string ModuleVersion => "1.1.0";
    public override string ModuleAuthor => "SnipeZilla";
    public override string ModuleDescription => "Keeps a server in line with the match the HLstatsZ daemon runs on it: teams, spectators, warm-up";

    public MatchConfig Config { get; set; } = new();

    private const string Tag = " \x04[HLstatsZ Match]\x01 ";

    // The match that is on
    private int _id;                                            // 0: none
    private bool _live;
    private DateTime _heard = DateTime.MinValue;                // when the daemon last sent it
    private readonly HashSet<uint>[] _teams = { new(), new() };   // the Steam account numbers of its two teams
    private string _title = "";                                 // its title: the name of the server while it lasts
    private string? _hostname;                                  // the name the server had before

    // What of the game is switched off while a match is on 
    private static readonly (string Name, char Kind)[] GameCvars =
    {
        ("mp_timelimit", 'f'), ("mp_maxrounds", 'i'), ("mp_halftime", 'b'), ("mp_match_can_clinch", 'b'),
        ("mp_autoteambalance", 'b'), ("mp_limitteams", 'i'), ("bot_quota", 'i'),
    };
    private readonly Dictionary<string, string> _saved = new();

    private bool Active => _id != 0;

    public void OnConfigParsed(MatchConfig config)
    {
        if (config.TimeoutSeconds < 90)
            config.TimeoutSeconds = 90;
        Config = config;
    }

    public override void Load(bool hotReload)
    {
        AddCommand("hlz_match", "HLstatsZ daemon: the match that is on", OnMatch);
        AddCommand("hlz_match_end", "HLstatsZ daemon: the match is over", OnMatchEnd);
        AddCommandListener("jointeam", OnJoinTeam, HookMode.Pre);
        RegisterEventHandler<EventPlayerTeam>(OnPlayerTeam);
        RegisterEventHandler<EventPlayerConnectFull>(OnConnectFull);
        RegisterListener<Listeners.OnMapStart>(OnMapStart);
        AddTimer(10.0f, Watch, TimerFlags.REPEAT);
    }

    // The plugin is unloaded during a match
    public override void Unload(bool hotReload)
    {
        if (Active)
            RestoreGame();
        _id = 0;
        _live = false;
    }

    private static void SayAll(string message)
    {
        foreach (var player in Utilities.GetPlayers())
        {
            if (player != null && player.IsValid && !player.IsBot)
                player.PrintToChat(message);
        }
    }

    private static void SayTo(CCSPlayerController player, string message)
    {
        player.PrintToChat(message);
    }

    /* -----------------------------------------------------------------------------------------------------------
     * The daemon
     * --------------------------------------------------------------------------------------------------------- */

    // hlz_match <matchId> <warmup|live> <class|all> <team 1> <team 2> "<title>"
    private void OnMatch(CCSPlayerController? player, CommandInfo command)
    {
        // The server console and RCON only
        if (player != null)
            return;
        if (command.ArgCount < 6 || !int.TryParse(command.ArgByIndex(1), out var id) || id <= 0)
        {
            command.ReplyToCommand("Usage: hlz_match <matchId> <warmup|live> <class|all> <team 1> <team 2> [\"title\"]   (sent by the HLstatsZ daemon)");
            return;
        }

        bool live = command.ArgByIndex(2).Equals("live", StringComparison.OrdinalIgnoreCase);
        for (int side = 0; side < 2; side++)
        {
            _teams[side].Clear();
            foreach (var part in command.ArgByIndex(4 + side).Split(',', StringSplitOptions.RemoveEmptyEntries))
            {
                if (uint.TryParse(part.Trim(), out var account) && account > 0)
                    _teams[side].Add(account);
            }
        }

        _title = command.ArgCount >= 7 ? command.ArgByIndex(6).Replace("\"", "").Replace(";", "").Trim() : "";

        bool begins  = _id != id;
        bool goes    = live && (begins || !_live);
        bool warmsUp = !live && (begins || _live);

        _id    = id;
        _live  = live;
        _heard = DateTime.UtcNow;

        if (begins)
        {
            SaveGame();
            SayAll(Tag + "A match is played on this server. Its players are put on their team; everybody else watches.");
            Logger.LogInformation($"[HLstatsZ Match] Match {id}: on ({_teams[0].Count} vs {_teams[1].Count} players)");
        }
        ApplyGame();

        foreach (var p in Utilities.GetPlayers())
        {
            if (p != null && p.IsValid)
                Enforce(p, begins);
        }

        if (goes)
        {
            // The end of the game's warm-up restarts the round: everybody starts the map together
            Server.ExecuteCommand("mp_warmup_end");
            SayAll(Tag + "The match is LIVE. Teams are locked.");
        }
        else if (warmsUp)
        {
            Server.ExecuteCommand("mp_warmup_pausetimer 1");
            Server.ExecuteCommand("mp_warmup_start");
            SayAll(Tag + "Warm-up. Type \x04ready\x01 in chat when you are.");
        }
    }

    // hlz_match_end <matchId>
    private void OnMatchEnd(CCSPlayerController? player, CommandInfo command)
    {
        if (player != null || !Active)
            return;
        if (command.ArgCount < 2 || (int.TryParse(command.ArgByIndex(1), out var id) && id == _id))
            EndMatch("The match is over. This server is open to everybody again.");
    }

    // No news of the daemon: it stopped, or lost the server. The match is not held for ever.
    private void Watch()
    {
        if (Active && (DateTime.UtcNow - _heard).TotalSeconds > Config.TimeoutSeconds)
        {
            Logger.LogWarning($"[HLstatsZ Match] Match {_id}: no news of the HLstatsZ daemon, given up");
            EndMatch("The match was given up (no news of HLstatsZ). This server is open to everybody again.");
        }
    }

    private void EndMatch(string message)
    {
        Logger.LogInformation($"[HLstatsZ Match] Match {_id}: off");
        _id   = 0;
        _live = false;
        _teams[0].Clear();
        _teams[1].Clear();
        _title = "";
        RestoreGame();
        // A new game for everybody
        Server.ExecuteCommand("mp_warmup_pausetimer 0");
        Server.ExecuteCommand("mp_restartgame 1");
        SayAll(Tag + message);
    }

    // The settings of the map (gamemode and server cfg) ran again: the ones of the match are put back
    private void OnMapStart(string mapName)
    {
        if (!Active)
            return;
        AddTimer(3.0f, () =>
        {
            if (!Active)
                return;
            ApplyGame();
            if (!_live)
            {
                Server.ExecuteCommand("mp_warmup_pausetimer 1");
                Server.ExecuteCommand("mp_warmup_start");
            }
        });
    }

    /* -----------------------------------------------------------------------------------------------------------
     * The game: what would end the map, swap or balance the teams, or fill them with bots is off during a match
     * --------------------------------------------------------------------------------------------------------- */

    private void SaveGame()
    {
        if (_saved.Count > 0)
            return;
        _hostname = ConVar<string>.Find("hostname")?.ValueAsString ?? "";
        foreach (var (name, kind) in GameCvars)
        {
            try
            {
                // ConVar<T> is typed: look the cvar up as the type it really is
                string? value = kind switch
                {
                    'b' => ConVar<bool>.Find(name) is { } b ? (b.Value ? "1" : "0") : null,
                    'f' => ConVar<float>.Find(name)?.Value.ToString(System.Globalization.CultureInfo.InvariantCulture),
                    _   => ConVar<int>.Find(name)?.Value.ToString(System.Globalization.CultureInfo.InvariantCulture),
                };
                if (value == null)
                    continue;
                _saved[name] = value;
            }
            catch (Exception ex)
            {
                Logger.LogWarning($"[HLstatsZ Match] {name} could not be read ({ex.Message}): it will not be set back");
            }
        }
    }

    private void ApplyGame()
    {
        foreach (var (name, _) in GameCvars)
        {
            if (_live && name == "mp_timelimit")
                continue;
            Server.ExecuteCommand($"{name} 0");
        }
        Server.ExecuteCommand("bot_kick");
        // The name of the server: the title of the match
        if (Config.Hostname && _title != "")
            Server.ExecuteCommand($"hostname \"{_title}\"");
    }

    private void RestoreGame()
    {
        foreach (var (name, value) in _saved)
            Server.ExecuteCommand($"{name} {value}");
        _saved.Clear();
        if (!string.IsNullOrWhiteSpace(_hostname))
        {
            var name = _hostname.Replace("\"", "").Replace(";", "");
            Server.ExecuteCommand($"hostname \"{name}\"");
        }
        _hostname = null;
    }

    /* -----------------------------------------------------------------------------------------------------------
     * The players
     * --------------------------------------------------------------------------------------------------------- */

    // The game team a player plays the match on (2 Terrorists, 3 CTs), or 0 for somebody who is not in it
    private int TeamOf(CCSPlayerController player)
    {
        if (player.IsBot || player.IsHLTV)
            return 0;
        uint account = (uint)(player.SteamID & 0xFFFFFFFF);
        if (account == 0)
            return 0;
        if (_teams[0].Contains(account))
            return 2;
        if (_teams[1].Contains(account))
            return 3;
        return 0;
    }

    private static void Kick(CCSPlayerController player, string reason)
    {
        Server.ExecuteCommand($"kickid {player.UserId} \"{reason}\"");
    }

    // Puts a player where the match has them: its players on their team, the others in the spectators (or out)
    private void Enforce(CCSPlayerController player, bool tell)
    {
        if (!Active || !player.IsValid || player.IsHLTV || player.IsBot)
            return;

        int team = player.TeamNum;
        int want = TeamOf(player);

        if (want == 0)
        {
            if (!Config.Spectators)
            {
                Kick(player, "This server is reserved for a match. Come back after it");
                return;
            }
            if (team > 1)
            {
                player.ChangeTeam(CsTeam.Spectator);
                tell = true;
            }
            if (tell)
                SayTo(player, Tag + "You are not in this match: you can watch it.");
            return;
        }

        if (team != want)
        {
            player.ChangeTeam(want == 2 ? CsTeam.Terrorist : CsTeam.CounterTerrorist);
            SayTo(player, Tag + "You play this match on \x04" + (want == 2 ? "the Terrorists" : "the Counter-Terrorists") + "\x01.");
        }
    }

    // A team is picked. The players of the match are on theirs already and stay; the others watch.
    private HookResult OnJoinTeam(CCSPlayerController? player, CommandInfo info)
    {
        if (!Active || player == null || !player.IsValid || player.IsBot)
            return HookResult.Continue;

        int want = TeamOf(player);
        if (want == 0)
        {
            if (info.ArgByIndex(1).Trim() == "1" && player.TeamNum != 1)
                return HookResult.Continue;
            Enforce(player, true);
            return HookResult.Handled;
        }

        if (player.TeamNum == want)
            SayTo(player, Tag + "Teams are locked for the match.");
        else
            Enforce(player, false);
        return HookResult.Handled;
    }

    // Whatever moved a player (the game, an admin, another plugin): looked at again a moment later
    private HookResult OnPlayerTeam(EventPlayerTeam @event, GameEventInfo info)
    {
        var player = @event.Userid;
        if (Active && !@event.Disconnect && player != null && player.IsValid && !player.IsBot)
        {
            AddTimer(0.1f, () =>
            {
                if (player.IsValid)
                    Enforce(player, false);
            });
        }
        return HookResult.Continue;
    }

    // Somebody is in. When the server is full now, the last place is for a player of the match
    private HookResult OnConnectFull(EventPlayerConnectFull @event, GameEventInfo info)
    {
        var player = @event.Userid;
        if (!Active || player == null || !player.IsValid || player.IsBot || player.IsHLTV)
            return HookResult.Continue;

        bool inMatch = TeamOf(player) != 0;
        if (!inMatch && !Config.Spectators)
        {
            Kick(player, "This server is reserved for a match. Come back after it");
            return HookResult.Continue;
        }

        var all = Utilities.GetPlayers().Where(p => p != null && p.IsValid && !p.IsHLTV).ToList();
        if (all.Count >= Server.MaxPlayers)
        {
            if (!inMatch)
            {
                Kick(player, "A match is played on this server and it is full. Come back after it");
                return HookResult.Continue;
            }
            var away = all.FirstOrDefault(p => p.IsBot) ?? all.LastOrDefault(p => p != player && TeamOf(p) == 0);
            if (away != null)
                Kick(away, "Your place was needed by a player of the match. Come back after it");
        }

        AddTimer(1.0f, () =>
        {
            if (player.IsValid)
                Enforce(player, true);
        });
        return HookResult.Continue;
    }
}
