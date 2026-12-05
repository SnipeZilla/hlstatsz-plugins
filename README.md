# 🧩 Amxmodx, Sourcebans, CounterStrikeSharp
The base plugins needs for HLstatsZ and your bans administration

# 🧩 HLstatsZ Plugins

Keep your game servers light. HLstatsZ plugins do the heavy part in the [daemon](https://github.com/SnipeZilla/HLstatsZ), from the logs your servers already send, and the game server only prints the result. Most need no plugin in game at all: nothing to maintain there, and nothing for a game update to break.

| Plugin | What it does | In-game plugin | Daemon | Website |
|---|---|:-:|:-:|:-:|
| **Advertisement** | All your server messages from one page: timed, welcome and event messages, for every server, a game or one server. Can ask for a minimum of hours in the game, your Steam group or a maximum ping. | — | ✅ | ✅ |
| **ELO** | A FACEIT-like ladder for each game. Every map on a rated server is a match, and its teams win or lose ELO. Levels 1 to 10, placement matches, seasons. | — | ✅ | ✅ |
| **KAST** | Round-by-round impact, not just frags: the rounds where a player got a Kill or an Assist, Survived or was Traded. With ADR, a ladder, the MVP of each map and daily awards. | — | ✅ | ✅ |
| **Matches** | Challenge another clan, or run a whole tournament on your servers. HLstatsZ reserves the server, changes the maps, keeps the score and writes the results: you just play. | ✅ | ✅ | ✅ |
| **HLZBans** | The bans pages: SourceBans, SourceBans++ and AMXBans managed from HLstatsZ, without their websites. | ✅ | — | ✅ |

**Install.** Daemon: put the `.plib` file in `plugins/hlstatsz/`, next to `hlstats.pl`, and restart HLstatsZ. Website: copy the plugin's folder to `plugins/hlstatsz/` of [HLstatsZ Web](https://github.com/SnipeZilla/hlstatsz-web), then switch it on in *Admin › Plugins › Manage Plugins*. In-game plugins are in `amxmodx/`, `sourcemod/` and `CounterStrikeSharp/`.

**Write your own.** [Daemon guide](HLstatsZ/daemon/plugins/hlstatsz/Readme.md) · [Website guide](HLstatsZ/web/plugins/hlstatsz/Readme.md)

## 🤖 Build one with AI

HLstatsZ is a bare ranking system on purpose: kills, points, awards. Everything else is a plugin, and the two guides above describe every hook and function. Give them to an AI assistant with what you want, and it can write the plugin for you. Copy this prompt, and put your idea on its last line:

```text
Write a plugin for HLstatsZ, the game server statistics system.

Read these two guides first, in the repository https://github.com/SnipeZilla/hlstatsz-plugins.
They are the whole plugin API: use only what they describe, and nothing else of the daemon or the website.
- HLstatsZ/daemon/plugins/hlstatsz/Readme.md   the daemon side: one Perl file, YourPlugin.plib
- HLstatsZ/web/plugins/hlstatsz/Readme.md      the website side: a PHP folder, yourplugin/
The plugins in the same folders (Elo, Kast, Advertisement, Match) are working examples.

Rules to keep:
1. Work from the logs. No plugin on the game server, unless the log really lacks what you need.
2. Daemon side: its own package (HLZ::Plugin::YourPlugin), HLZ::plugin(name, version, api => 1) first,
   the file ends with 1; Website side: plugin.json with "api": 1 and "daemon": "YourPlugin.plib", and
   every PHP file starts with the IN_HLSTATS line of the guide.
3. If your plugin counts anything, count what HLstatsZ counts. The "counted" hooks (kill_counted,
   teamkill_counted, suicide_counted, points) are fired only when the daemon counted it. From a raw
   hook (kill, line, world_action), ask the daemon first:
   return if HLZ::not_counted($e->{server}, $e->{killer}, $e->{victim});
4. Bots are players in the hooks: check is_bot. Never rank, reward or store a bot unless I ask for it.
5. Database: your tables are named hlstats_<YourPlugin>_..., InnoDB, utf8mb4, utf8mb4_general_ci.
   One side creates them, in numbered steps (HLZ::db_update, or update.php) that can run twice
   without harm. Never write a table of HLstatsZ: points go through HLZ::give_points().
6. Settings are declared once, in HLZ::plugin(settings => { name => [default, least, most] }): no
   default and no bound anywhere else, on either side. The daemon reads them with HLZ::settings(), the
   website with pluginSetting(), pluginSettingInput() and pluginSettingsSave().
7. Keep the daemon fast. It handles one log line at a time and waits for you: no sleep, no query for
   every kill. Count in memory, write from a timer and at shutdown, take the settings from
   HLZ::settings(\&code), which is called when they change, and use HLZ::http_get() and HLZ::ask(),
   which do not wait.
8. Keep what you count by server ($e->{addr}), and clean it at map_change, player_leave, server_down.
9. Awards and actions carry the name of the plugin in their code (yourplugin_mvp). Icons are .svg
   files in awards/ of the website folder.
10. Website: escape everything you print, protect each form with the token of the guide, put every
    text in lang/us.json, and style with the classes of the site so that every theme fits.
11. When something keeps the plugin from working, tell the admin with HLZ::problem(), in one sentence
    that says what to do.

Give me the files in the layout of the repository, version 1.0.0, with a short README: what it does,
how to install it, its settings, and what you could not test.

What I want: <describe your plugin here>
```

The assistant needs to read the two guides: one that can open the repository does it by itself, and with any other, attach the two `Readme.md` files to your message.


### Example 😁
```
What I want: kill assists for Counter-Strike 1.6 (game code cstrike), with no plugin on the game
server. CS 1.6 writes no assist line, so work them out from the damage lines of the log
(mp_logdetail 3: "attacked ... (damage "N")"): when a player is killed, every other enemy who did
at least 40 damage to him in that life gets an assist. The killer gets none, a team mate of the
victim gets none, and the damage is forgotten when the victim dies or the round ends.
- Count only what HLstatsZ counts (HLZ::not_counted), and never a bot.
- Keep the assists per player: a total since the start (global) and one per day.
- Two awards: a daily award "Most Assists" for the best of the day, and a global one for the best
  since the start, each with an .svg icon, and ribbons at 5, 10 and 25 wins of the daily award.
- Website: the assists of a player on his page (total, and per kill), and a ladder page of the game.
- One setting: the damage that makes an assist (default 40, 1 to 100).
- Tell the admin with HLZ::problem() when a server of the game sends no damage lines
  (mp_logdetail is not 3).
```
