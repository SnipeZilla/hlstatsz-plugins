/**
 * HLstatsZ - Real-time player and clan rankings and statistics
 * Originally HLstatsX Community Edition by Nicholas Hastings (2008-20XX)
 * Based on ELstatsNEO by Malte Bayer, HLstatsX by Tobias Oetzel, and HLstats by Simon Garner
 *
 * HLstats > HLstatsX > HLstatsX:CE > HLstatsZ
 * This program is free software; you can redistribute it and/or modify it under the terms of the GNU General
 * Public License as published by the Free Software Foundation; either version 2 of the License, or (at your
 * option) any later version.
 *
 * For current support and updates:
 *    https://snipezilla.com
 *    https://github.com/SnipeZilla
 *
 *
 * HLstatsZ Match for AMX Mod X: what a Half-Life game server does while the HLstatsZ daemon runs a match on it.
 *
 * Settings (set them in server.cfg or amxx.cfg if the defaults do not fit):
 *   hlz_match_spectators 1   players who are not in the match can watch it (0: they are kicked)
 *   hlz_match_restart 1      the round is restarted when a map goes live (sv_restart, Day of Defeat:
 *                            mp_clan_restartround)
 *   hlz_match_hostname 1     the server is named after the match while it lasts
 *   hlz_match_timeout 180    seconds without news of the daemon before the match is given up
 */

#include <amxmodx>
#include <amxmisc>
#include <cstrike>
#include <dodfun>
#include <hamsandwich>

#define VERSION      "1.0.0"
#define TAG          "[HLstatsZ Match]"
#define MAX_SIDE     12          // players of a team, at most
#define STATE_NONE   0
#define STATE_WARMUP 1
#define STATE_LIVE   2

#define GAME_OTHER   0
#define GAME_CS      1           // Counter-Strike, Condition Zero
#define GAME_DOD     2           // Day of Defeat
#define GAME_TFC     3           // Team Fortress Classic

#define TASK_WATCH   54301
#define TASK_ENFORCE 54302
#define TASK_APPLY   54303
#define TASK_SPAWN   54400       // + the client index

new g_iGame = GAME_OTHER
new bool:g_bCZ = false                   // Condition Zero: one class more, the class the game picks is the 6th

// The match that is on
new g_iMatch = 0                         // its id; 0: none
new g_iState = STATE_NONE
new g_iHeard = 0                         // when the daemon last sent it (get_systime())
new g_sTitle[64]                         // its title: the name of the server while it lasts
// Its players, by the end of their Steam ID: "Y:Z" of STEAM_X:Y:Z
new g_sPlayers[2][MAX_SIDE][24]
new g_iCount[2]

// When each client was last told where he plays (the plugin looks every 2 seconds)
new g_iTold[MAX_PLAYERS + 1]

new g_pSpectators, g_pRestart, g_pHostname, g_pTimeout

// What of the game is switched off while a match is on. The first, the time limit, during a warm-up only: while a
// map is live, the daemon sets it.
new const g_sGameCvars[][] = {
	"mp_timelimit", "mp_winlimit", "mp_maxrounds", "mp_fraglimit", "mp_autoteambalance", "mp_limitteams", "bot_quota"
}


/* ---------------------------------------------------------------------------------------------------------------
 * The modules of the games: the one of another game is not needed (the plugin loads without it)
 * ------------------------------------------------------------------------------------------------------------- */

public plugin_natives()
{
	set_module_filter("module_filter")
	set_native_filter("native_filter")
}

public module_filter(const library[], LibType:type)
{
	if (equal(library, "cstrike") || equal(library, "dodfun"))
		return PLUGIN_HANDLED
	return PLUGIN_CONTINUE
}

// (a native of a module that is not there: never called on that game)
public native_filter(const name[], index, trap)
{
	return trap ? PLUGIN_CONTINUE : PLUGIN_HANDLED
}


public plugin_init()
{
	register_plugin("HLstatsZ Match", VERSION, "SnipeZilla")
	register_cvar("hlz_match_version", VERSION, FCVAR_SERVER|FCVAR_SPONLY)
	g_pSpectators = register_cvar("hlz_match_spectators", "1")
	g_pRestart    = register_cvar("hlz_match_restart", "1")
	g_pHostname   = register_cvar("hlz_match_hostname", "1")
	g_pTimeout    = register_cvar("hlz_match_timeout", "180")

	register_srvcmd("hlz_match",     "Command_Match",    -1, "<matchId> <warmup|live> <class|all> <team 1> <team 2> ^"<title>^" - sent by the HLstatsZ daemon")
	register_srvcmd("hlz_match_end", "Command_MatchEnd", -1, "<matchId> - sent by the HLstatsZ daemon")

	new mod[32]
	get_modname(mod, charsmax(mod))
	if (equali(mod, "cstrike") || equali(mod, "czero"))
	{
		g_iGame = GAME_CS
		g_bCZ   = equali(mod, "czero") ? true : false
	}
	else if (equali(mod, "dod"))
		g_iGame = GAME_DOD
	else if (equali(mod, "tfc"))
		g_iGame = GAME_TFC

	// A team is picked: the players of the match are on theirs already and stay, the others watch
	register_clcmd("jointeam",    "Command_JoinTeam")
	register_clcmd("chooseteam",  "Command_JoinTeam")
	register_clcmd("changeteam",  "Command_JoinTeam")
	register_clcmd("spectate",    "Command_JoinTeam")

	set_task(10.0, "Task_Watch",   TASK_WATCH,   _, _, "b")
	set_task(2.0,  "Task_Enforce", TASK_ENFORCE, _, _, "b")

	// A match that was on before the map changed
	LoadMatch()
}

// The settings of the map ran (server.cfg): the ones of the match are put back
public plugin_cfg()
{
	if (g_iMatch)
		set_task(3.0, "Task_Apply", TASK_APPLY)
}

public Task_Apply()
{
	if (!g_iMatch)
		return
	ApplyGame()
	EnforceAll(false)
}


/* ---------------------------------------------------------------------------------------------------------------
 * The daemon
 * ------------------------------------------------------------------------------------------------------------- */

// hlz_match <matchId> <warmup|live> <class|all> <team 1> <team 2> "<title>"
public Command_Match()
{
	if (read_argc() < 6)
	{
		server_print("Usage: hlz_match <matchId> <warmup|live> <class|all> <team 1> <team 2> [^"title^"]   (sent by the HLstatsZ daemon)")
		return PLUGIN_HANDLED
	}

	new arg[16]
	read_argv(1, arg, charsmax(arg))
	new id = str_to_num(arg)
	if (id <= 0)
		return PLUGIN_HANDLED

	read_argv(2, arg, charsmax(arg))
	new phase = equali(arg, "live") ? STATE_LIVE : STATE_WARMUP

	new teams[2][256]
	read_argv(4, teams[0], charsmax(teams[]))
	read_argv(5, teams[1], charsmax(teams[]))

	new title[64]
	if (read_argc() >= 7)
		read_argv(6, title, charsmax(title))

	new bool:begins  = (g_iMatch != id)
	new bool:goes    = (phase == STATE_LIVE && (begins || g_iState != STATE_LIVE))
	new bool:warmsUp = (phase == STATE_WARMUP && !begins && g_iState == STATE_LIVE)

	g_iMatch = id
	g_iState = phase
	g_iHeard = get_systime()
	SetTitle(title)
	ReadTeam(teams[0], 0)
	ReadTeam(teams[1], 1)

	if (begins)
	{
		SaveGame()
		SayAll("A match is played on this server. Its players are put on their team; everybody else watches.")
		log_amx("Match %d: on (%d vs %d players)", id, g_iCount[0], g_iCount[1])
	}
	KeepMatch(teams[0], teams[1])
	ApplyGame()
	EnforceAll(begins)

	if (goes)
	{
		if (get_pcvar_num(g_pRestart))
		{
			if (g_iGame == GAME_CS)
				server_cmd("sv_restart 1")
			else if (g_iGame == GAME_DOD)
				server_cmd("mp_clan_restartround 1")
		}
		SayAll("The match is LIVE. Teams are locked.")
	}
	else if (warmsUp)
	{
		SayAll("Warm-up. Type ready in chat when you are.")
	}
	return PLUGIN_HANDLED
}

// hlz_match_end <matchId>
public Command_MatchEnd()
{
	new arg[16]
	read_argv(1, arg, charsmax(arg))
	if (g_iMatch && (read_argc() < 2 || str_to_num(arg) == g_iMatch))
		EndMatch("The match is over. This server is open to everybody again.")
	return PLUGIN_HANDLED
}

// No news of the daemon: it stopped, or lost the server. The match is not held for ever.
public Task_Watch()
{
	if (g_iMatch && get_systime() - g_iHeard > max(90, get_pcvar_num(g_pTimeout)))
	{
		log_amx("Match %d: no news of the HLstatsZ daemon for %d seconds, given up", g_iMatch, get_systime() - g_iHeard)
		EndMatch("The match was given up (no news of HLstatsZ). This server is open to everybody again.")
	}
}

EndMatch(const message[])
{
	log_amx("Match %d: off", g_iMatch)
	g_iMatch    = 0
	g_iState    = STATE_NONE
	g_iCount[0] = 0
	g_iCount[1] = 0
	g_sTitle[0] = 0
	RestoreGame()
	ForgetMatch()
	SayAll(message)
}

// The title as it can be the name of the server and a value of the localinfo: no quote, no backslash, no semicolon
SetTitle(const title[])
{
	copy(g_sTitle, charsmax(g_sTitle), title)
	replace_all(g_sTitle, charsmax(g_sTitle), "^"", "")
	replace_all(g_sTitle, charsmax(g_sTitle), "\", "")
	replace_all(g_sTitle, charsmax(g_sTitle), ";", "")
	trim(g_sTitle)
}

// "371349,53517778" into the ends of their Steam IDs ("1:185674", "0:26758889"); "0" is nobody
ReadTeam(const list[], side)
{
	g_iCount[side] = 0
	new rest[256], next[256], part[24]
	copy(rest, charsmax(rest), list)
	while (rest[0] && g_iCount[side] < MAX_SIDE)
	{
		strtok2(rest, part, charsmax(part), next, charsmax(next), ',', TRIM_FULL)
		copy(rest, charsmax(rest), next)
		if (AccountToAuth(part, g_sPlayers[side][g_iCount[side]], charsmax(g_sPlayers[][])))
			g_iCount[side]++
	}
}

// The account number N of a Steam ID into "Y:Z" (STEAM_X:Y:Z, N = Z * 2 + Y). Divided by 2 on its digits: an
// account number can be past what a cell holds. False for 0, and for what is not a number.
bool:AccountToAuth(const number[], out[], len)
{
	new half[16], h = 0, rest = 0, bool:any = false
	for (new i = 0; number[i]; i++)
	{
		if (number[i] < '0' || number[i] > '9' || i > 12)
			return false
		new digit = rest * 10 + (number[i] - '0')
		if (number[i] != '0')
			any = true
		if (h || digit >= 2)
			half[h++] = '0' + digit / 2
		rest = digit % 2
	}
	if (!any)
		return false
	if (!h)
		half[h++] = '0'
	half[h] = 0
	formatex(out, len, "%d:%s", rest, half)
	return true
}


/* ---------------------------------------------------------------------------------------------------------------
 * Across a map change: AMX Mod X loads the plugin again, the localinfo of the server stays
 * ------------------------------------------------------------------------------------------------------------- */

KeepMatch(const team1[], const team2[])
{
	new value[16]
	num_to_str(g_iMatch, value, charsmax(value))
	set_localinfo("hlz_m_id", value)
	set_localinfo("hlz_m_state", g_iState == STATE_LIVE ? "live" : "warmup")
	num_to_str(g_iHeard, value, charsmax(value))
	set_localinfo("hlz_m_heard", value)
	set_localinfo("hlz_m_title", g_sTitle)
	KeepList("hlz_m_t1", team1)
	KeepList("hlz_m_t2", team2)
}

LoadMatch()
{
	new value[16]
	get_localinfo("hlz_m_id", value, charsmax(value))
	new id = str_to_num(value)
	if (id <= 0)
		return

	g_iMatch = id
	get_localinfo("hlz_m_state", value, charsmax(value))
	g_iState = equal(value, "live") ? STATE_LIVE : STATE_WARMUP
	get_localinfo("hlz_m_heard", value, charsmax(value))
	g_iHeard = str_to_num(value)
	get_localinfo("hlz_m_title", g_sTitle, charsmax(g_sTitle))

	new team[256]
	KeptList("hlz_m_t1", team, charsmax(team))
	ReadTeam(team, 0)
	KeptList("hlz_m_t2", team, charsmax(team))
	ReadTeam(team, 1)
	// (given up by Task_Watch when the daemon has not sent it for too long)
}

ForgetMatch()
{
	set_localinfo("hlz_m_id", "")
	set_localinfo("hlz_m_state", "")
	set_localinfo("hlz_m_heard", "")
	set_localinfo("hlz_m_title", "")
	KeepList("hlz_m_t1", "")
	KeepList("hlz_m_t2", "")
}

// A value of the localinfo has 127 characters at most: a longer list is kept in two
KeepList(const key[], const list[])
{
	new first[100], second[100], more[16]
	copy(first, charsmax(first), list)
	second[0] = 0
	if (strlen(list) > charsmax(first))
		copy(second, charsmax(second), list[charsmax(first)])
	formatex(more, charsmax(more), "%s_2", key)
	set_localinfo(key, first)
	set_localinfo(more, second)
}

KeptList(const key[], out[], len)
{
	new second[100], more[16]
	get_localinfo(key, out, len)
	formatex(more, charsmax(more), "%s_2", key)
	get_localinfo(more, second, charsmax(second))
	add(out, len, second)
}


/* ---------------------------------------------------------------------------------------------------------------
 * The game: what would end the map, move players or fill the teams is off while a match is on
 * ------------------------------------------------------------------------------------------------------------- */

SaveGame()
{
	new saved[4]
	get_localinfo("hlz_m_saved", saved, charsmax(saved))
	if (saved[0])
		return

	new key[16], value[64]
	for (new i = 0; i < sizeof(g_sGameCvars); i++)
	{
		value[0] = 0
		if (cvar_exists(g_sGameCvars[i]))
			get_cvar_string(g_sGameCvars[i], value, charsmax(value))
		formatex(key, charsmax(key), "hlz_m_c%d", i)
		set_localinfo(key, value)
	}
	new hostname[100]
	get_cvar_string("hostname", hostname, charsmax(hostname))
	// (a value of the localinfo has no quote and no backslash)
	replace_all(hostname, charsmax(hostname), "^"", "")
	replace_all(hostname, charsmax(hostname), "\", "")
	set_localinfo("hlz_m_host", hostname)
	set_localinfo("hlz_m_saved", "1")
}

ApplyGame()
{
	for (new i = 0; i < sizeof(g_sGameCvars); i++)
	{
		if (i == 0 && g_iState == STATE_LIVE)
			continue
		if (cvar_exists(g_sGameCvars[i]))
			set_cvar_num(g_sGameCvars[i], 0)
	}
	// The name of the server: the title of the match
	if (g_sTitle[0] && get_pcvar_num(g_pHostname))
		set_cvar_string("hostname", g_sTitle)
}

RestoreGame()
{
	new saved[4]
	get_localinfo("hlz_m_saved", saved, charsmax(saved))
	if (!saved[0])
		return

	new key[16], value[64]
	for (new i = 0; i < sizeof(g_sGameCvars); i++)
	{
		formatex(key, charsmax(key), "hlz_m_c%d", i)
		get_localinfo(key, value, charsmax(value))
		if (value[0] && cvar_exists(g_sGameCvars[i]))
			set_cvar_string(g_sGameCvars[i], value)
		set_localinfo(key, "")
	}
	new hostname[100]
	get_localinfo("hlz_m_host", hostname, charsmax(hostname))
	if (hostname[0])
		set_cvar_string("hostname", hostname)
	set_localinfo("hlz_m_host", "")
	set_localinfo("hlz_m_saved", "")
}


/* ---------------------------------------------------------------------------------------------------------------
 * The players
 * ------------------------------------------------------------------------------------------------------------- */

// The side a client plays the match on (1 or 2), 0 for somebody who is not in it. -1 while his Steam ID is not
// known yet.
SideOf(id)
{
	if (is_user_bot(id) || is_user_hltv(id))
		return 0
	new auth[40]
	get_user_authid(id, auth, charsmax(auth))
	if (!auth[0] || equal(auth, "STEAM_ID_PENDING"))
		return -1
	new colon = contain(auth, ":")
	if (!equal(auth, "STEAM_", 6) || colon < 0)
		return 0
	for (new side = 0; side < 2; side++)
	{
		for (new i = 0; i < g_iCount[side]; i++)
		{
			if (equal(g_sPlayers[side][i], auth[colon + 1]))
				return side + 1
		}
	}
	return 0
}

// The team of the game a client is on, as a side: 1 or 2, 0 for none (spectators, not chosen yet)
TeamOf(id)
{
	new team = get_user_team(id)
	return (team == 1 || team == 2) ? team : 0
}

SideName(side)
{
	new name[32]
	switch (g_iGame)
	{
		case GAME_DOD: copy(name, charsmax(name), side == 1 ? "the Allies" : "the Axis")
		case GAME_TFC: copy(name, charsmax(name), side == 1 ? "Blue" : "Red")
		default:       copy(name, charsmax(name), side == 1 ? "the Terrorists" : "the Counter-Terrorists")
	}
	return name
}

Kick(id, const reason[])
{
	server_cmd("kick #%d ^"%s^"", get_user_userid(id), reason)
}

EnforceAll(bool:tell)
{
	new players[MAX_PLAYERS], count
	get_players(players, count)
	for (new i = 0; i < count; i++)
		Enforce(players[i], tell)
}

// Every 2 seconds: whatever moved a player (the game, an admin, another plugin) is put right
public Task_Enforce()
{
	if (g_iMatch)
		EnforceAll(false)
}

// Puts a client where the match has him: its players on their team, the others in the spectators (or out)
Enforce(id, bool:tell)
{
	if (!g_iMatch || !is_user_connected(id) || is_user_hltv(id))
		return
	if (is_user_bot(id))
	{
		Kick(id, "A match is played on this server")
		return
	}

	new side = SideOf(id)
	if (side < 0)
		return
	new team = TeamOf(id)

	if (!side)
	{
		if (!get_pcvar_num(g_pSpectators))
		{
			Kick(id, "This server is reserved for a match. Come back after it")
			return
		}
		if (team && g_iGame != GAME_OTHER)
		{
			ToSpectators(id)
			tell = true
		}
		if (tell)
			SayTo(id, "You are not in this match: you can watch it.")
		return
	}

	if (team != side && g_iGame != GAME_OTHER)
	{
		ToSide(id, side)
		// (told once in a while, when the game does not let him change at once)
		if (get_systime() - g_iTold[id] >= 30)
		{
			g_iTold[id] = get_systime()
			SayTo(id, "You play this match on %s.", SideName(side))
		}
	}
}

ToSide(id, side)
{
	switch (g_iGame)
	{
		case GAME_CS:
		{
			if (TeamOf(id))
			{
				// From the other team: without the game's one change a round
				if (is_user_alive(id))
					user_kill(id, 1)
				cs_set_user_team(id, side == 1 ? CS_TEAM_T : CS_TEAM_CT)
			}
			else
			{
				// From the spectators, or not chosen yet: as the player would, with the class the game picks
				engclient_cmd(id, "jointeam", side == 1 ? "1" : "2")
				engclient_cmd(id, "joinclass", g_bCZ ? "6" : "5")
			}
			// In a warm-up, he plays at once
			if (g_iState == STATE_WARMUP)
			{
				remove_task(TASK_SPAWN + id)
				set_task(0.5, "Task_Spawn", TASK_SPAWN + id)
			}
		}
		case GAME_DOD: dod_set_user_team(id, side == 1 ? ALLIES : AXIS, 1)
		case GAME_TFC: engclient_cmd(id, "jointeam", side == 1 ? "1" : "2")
	}
}

public Task_Spawn(task)
{
	new id = task - TASK_SPAWN
	if (g_iMatch && is_user_connected(id) && !is_user_alive(id) && TeamOf(id) && TeamOf(id) == SideOf(id))
		ExecuteHamB(Ham_CS_RoundRespawn, id)
}

ToSpectators(id)
{
	if (is_user_alive(id))
		user_kill(id, 1)
	if (g_iGame == GAME_CS)
		cs_set_user_team(id, CS_TEAM_SPECTATOR)
	else
		engclient_cmd(id, "spectate")
}

// A team is picked. The players of the match are on theirs already and stay; the others watch.
public Command_JoinTeam(id)
{
	if (!g_iMatch || g_iGame == GAME_OTHER || is_user_bot(id))
		return PLUGIN_CONTINUE

	new side = SideOf(id)
	if (side < 0)
		return PLUGIN_HANDLED

	new command[16], arg[8]
	read_argv(0, command, charsmax(command))
	read_argv(1, arg, charsmax(arg))

	new bool:menu = !equali(command, "jointeam") && !equali(command, "spectate")

	if (!side)
	{
		// The menu of the teams, and the spectators: let through
		if (menu || equali(command, "spectate") || (g_iGame == GAME_CS && equal(arg, "6")))
			return PLUGIN_CONTINUE
		Enforce(id, true)
		return PLUGIN_HANDLED
	}

	if (TeamOf(id) == side)
	{
		SayTo(id, "Teams are locked for the match.")
		return PLUGIN_HANDLED
	}
	// The menu of the teams, and his team as he picks it: let through
	if (menu || (equali(command, "jointeam") && str_to_num(arg) == side))
		return PLUGIN_CONTINUE
	Enforce(id, false)
	return PLUGIN_HANDLED
}

// Somebody is in, his Steam ID known. When the server is full now, the last place is for a player of the match:
// somebody who watches gives his.
public client_authorized(id, const authid[])
{
	if (!g_iMatch || is_user_bot(id) || is_user_hltv(id))
		return

	new bool:player = SideOf(id) > 0
	if (!player && !get_pcvar_num(g_pSpectators))
	{
		Kick(id, "This server is reserved for a match. Come back after it")
		return
	}
	if (get_playersnum(1) < MaxClients)
		return
	if (!player)
	{
		Kick(id, "A match is played on this server and it is full. Come back after it")
		return
	}

	// A bot first, else the one who came last of those who watch (not an admin with a reserved slot)
	new players[MAX_PLAYERS], count, out = 0, least = 0
	get_players(players, count)
	for (new i = 0; i < count; i++)
	{
		new other = players[i]
		if (other == id || is_user_hltv(other))
			continue
		if (is_user_bot(other))
		{
			out = other
			break
		}
		if (SideOf(other) != 0 || (get_user_flags(other) & (ADMIN_RESERVATION|ADMIN_IMMUNITY)))
			continue
		new since = get_user_time(other, 1)
		if (!out || since < least)
		{
			out   = other
			least = since
		}
	}
	if (out)
		Kick(out, "Your place was needed by a player of the match. Come back after it")
}

public client_putinserver(id)
{
	g_iTold[id] = 0
	if (g_iMatch && !is_user_bot(id))
		set_task(1.0, "Task_Enter", id)
}

public Task_Enter(id)
{
	if (is_user_connected(id))
		Enforce(id, true)
}

public client_disconnected(id)
{
	remove_task(id)
	remove_task(TASK_SPAWN + id)
}

SayAll(const message[])
{
	client_print(0, print_chat, "%s %s", TAG, message)
}

SayTo(id, const format[], any:...)
{
	new message[160]
	vformat(message, charsmax(message), format, 3)
	client_print(id, print_chat, "%s %s", TAG, message)
}
