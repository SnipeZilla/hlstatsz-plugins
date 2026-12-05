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
 * HLstatsZ Match: what a game server does while the HLstatsZ daemon runs a match on it.
 *
 * The daemon runs the match (plugins/hlstatsz/Match.plib): it knows who plays, reads "ready" in chat, keeps the
 * clock of each map, counts the points and changes the map. This plugin keeps the server in line with it: the
 * players of the match are put on their team and stay there, everybody else watches, the class of the match is the
 * only one that can be played, the server is named after the match, and nothing of the game (win limits, team
 * balance, bots) gets in the way. The time limit is off during a warm-up; while a map is live it is the daemon's,
 * which sets it to run out with the map (the game shows the time left). When the match is over, the server is as it
 * was, its name too.
 *
 * Who plays can change during a warm-up: the daemon gives the place of a player who did not come to a substitute
 * of the team, or to somebody on the server who types "join" in chat (a match that takes walk-ins), and sends the
 * teams again.
 *
 * The daemon talks to the plugin over RCON:
 *
 *   hlz_match <matchId> <warmup|live> <class|all> <team 1> <team 2> "<title>"
 *       The match that is on. The server takes its title for name (hostname) while it lasts. A team is the Steam account numbers of its players, separated by commas (the
 *       number N of [U:1:N]), or 0 for none. The first team plays RED (Terrorists), the second BLU (CTs).
 *       Sent at each warm-up, when a map goes live, and once a minute while the match lasts: a server that
 *       hears nothing for hlz_match_timeout seconds takes the match for lost and goes back to normal.
 *
 *   hlz_match_end <matchId>
 *       The match is over, or cancelled.
 *
 * Games: Team Fortress 2 (teams and class) and Counter-Strike: Source (teams). Other Source games with two
 * teams (2 and 3) and a spectator team (1) get the teams.
 *
 * Settings (cfg/sourcemod/hlstatsz_match.cfg is not written: set them in server.cfg if the defaults do not fit):
 *   hlz_match_spectators 1   players who are not in the match can watch it (0: they are kicked)
 *   hlz_match_restart 1      the round is restarted when a map goes live
 *   hlz_match_hostname 1     the server is named after the match while it lasts
 *   hlz_match_timeout 180    seconds without news of the daemon before the match is given up
 */

#pragma semicolon 1

#include <sourcemod>
#include <sdktools>
#undef REQUIRE_EXTENSIONS
#include <tf2>
#include <tf2_stocks>
#define REQUIRE_EXTENSIONS

#pragma newdecls required

#define VERSION      "1.1.0"
#define TAG          "\x04[HLstatsZ Match]\x01"
#define MAX_SIDE     16          // players of a team, at most
#define TEAM_SPEC    1
#define STATE_NONE   0
#define STATE_WARMUP 1
#define STATE_LIVE   2

public Plugin myinfo = {
	name        = "HLstatsZ Match",
	author      = "SnipeZilla",
	description = "Keeps a server in line with the match the HLstatsZ daemon runs on it: teams, class, spectators",
	version     = VERSION,
	url         = "https://snipezilla.com"
};

// The match that is on
int  g_iMatch = 0;                       // its id; 0: none
int  g_iState = STATE_NONE;
int  g_iLastHeard = 0;                   // when the daemon last sent it
char g_sClass[32];                       // the class it is played with ("" : any)
int  g_iAccounts[2][MAX_SIDE];           // the Steam account numbers of its two teams
int  g_iCount[2];

char g_sTitle[128];                      // its title: the name of the server while it lasts
char g_sHostname[256];                   // the name the server had before

bool g_bTF2 = false;                     // Team Fortress 2: classes
bool g_bTFNatives = false;               // the TF2 extension is there

Handle g_hSpectators = INVALID_HANDLE;
Handle g_hRestart    = INVALID_HANDLE;
Handle g_hTimeout    = INVALID_HANDLE;
Handle g_hHostname   = INVALID_HANDLE;

// What of the game is switched off while a match is on, and what it was before. The first, the time limit, during
// a warm-up only: while a map is live, the daemon sets it.
char g_sGameCvars[][] = {
	"mp_timelimit", "mp_winlimit", "mp_maxrounds", "mp_autoteambalance", "mp_teams_unbalance_limit",
	"mp_scrambleteams_auto", "mp_limitteams", "tf_bot_quota", "bot_quota"
};
char g_sSaved[sizeof(g_sGameCvars)][32];
bool g_bSaved = false;


public APLRes AskPluginLoad2(Handle myself, bool late, char[] error, int err_max)
{
	MarkNativeAsOptional("TF2_SetPlayerClass");
	MarkNativeAsOptional("TF2_GetPlayerClass");
	MarkNativeAsOptional("TF2_RespawnPlayer");
	return APLRes_Success;
}

public void OnPluginStart()
{
	char game[32];
	GetGameFolderName(game, sizeof(game));
	g_bTF2 = StrEqual(game, "tf", false);

	CreateConVar("hlz_match_version", VERSION, "HLstatsZ Match", FCVAR_NOTIFY|FCVAR_DONTRECORD);
	g_hSpectators = CreateConVar("hlz_match_spectators", "1", "Players who are not in the match can watch it (0: they are kicked)");
	g_hRestart    = CreateConVar("hlz_match_restart", "1", "The round is restarted when a map of a match goes live");
	g_hHostname   = CreateConVar("hlz_match_hostname", "1", "The server is named after the match while it lasts");
	g_hTimeout    = CreateConVar("hlz_match_timeout", "180", "Seconds without news of the HLstatsZ daemon before a match is given up", 0, true, 90.0);

	RegServerCmd("hlz_match",     Command_Match, "HLstatsZ daemon: the match that is on");
	RegServerCmd("hlz_match_end", Command_MatchEnd, "HLstatsZ daemon: the match is over");

	AddCommandListener(Listener_JoinTeam, "jointeam");
	AddCommandListener(Listener_JoinTeam, "spectate");
	AddCommandListener(Listener_JoinTeam, "autoteam");
	AddCommandListener(Listener_JoinClass, "joinclass");
	AddCommandListener(Listener_JoinClass, "join_class");

	HookEvent("player_team",  Event_PlayerTeam,  EventHookMode_Post);
	HookEvent("player_spawn", Event_PlayerSpawn, EventHookMode_Post);

	CreateTimer(10.0, Timer_Watch, _, TIMER_REPEAT);
}

public void OnAllPluginsLoaded()
{
	g_bTFNatives = g_bTF2 && GetFeatureStatus(FeatureType_Native, "TF2_SetPlayerClass") == FeatureStatus_Available;
}

public void OnPluginEnd()
{
	if (g_iMatch)
	{
		RestoreGame();
	}
}

// server.cfg ran again (a new map): the settings of the match are put back
public void OnConfigsExecuted()
{
	if (g_iMatch)
	{
		ApplyGame();
	}
}


/* ---------------------------------------------------------------------------------------------------------------
 * The daemon
 * ------------------------------------------------------------------------------------------------------------- */

// hlz_match <matchId> <warmup|live> <class|all> <team 1> <team 2> "<title>"
public Action Command_Match(int args)
{
	if (args < 5)
	{
		PrintToServer("Usage: hlz_match <matchId> <warmup|live> <class|all> <team 1> <team 2> [\"title\"]   (sent by the HLstatsZ daemon)");
		return Plugin_Handled;
	}

	char arg[512];
	GetCmdArg(1, arg, sizeof(arg));
	int id = StringToInt(arg);
	if (id <= 0)
	{
		return Plugin_Handled;
	}

	GetCmdArg(2, arg, sizeof(arg));
	int phase = StrEqual(arg, "live", false) ? STATE_LIVE : STATE_WARMUP;

	char cls[32];
	GetCmdArg(3, cls, sizeof(cls));
	if (StrEqual(cls, "all", false) || !g_bTF2)
	{
		cls[0] = '\0';
	}

	for (int side = 0; side < 2; side++)
	{
		GetCmdArg(4 + side, arg, sizeof(arg));
		g_iCount[side] = ReadAccounts(arg, g_iAccounts[side], MAX_SIDE);
	}

	g_sTitle[0] = '\0';
	if (args >= 6)
	{
		GetCmdArg(6, g_sTitle, sizeof(g_sTitle));
		ReplaceString(g_sTitle, sizeof(g_sTitle), "\"", "");
		ReplaceString(g_sTitle, sizeof(g_sTitle), ";", "");
		TrimString(g_sTitle);
	}

	bool begins  = (g_iMatch != id);
	bool goes    = (phase == STATE_LIVE && (begins || g_iState != STATE_LIVE));
	bool warmsUp = (phase == STATE_WARMUP && !begins && g_iState == STATE_LIVE);

	g_iMatch     = id;
	g_iState     = phase;
	g_iLastHeard = GetTime();
	strcopy(g_sClass, sizeof(g_sClass), cls);

	if (begins)
	{
		SaveGame();
		PrintToChatAll("%s A match is played on this server. Its players are put on their team; everybody else watches.", TAG);
		LogMessage("Match %d: on (%d vs %d players%s%s)", id, g_iCount[0], g_iCount[1], g_sClass[0] ? ", class " : "", g_sClass);
	}
	ApplyGame();

	for (int client = 1; client <= MaxClients; client++)
	{
		if (IsClientInGame(client))
		{
			Enforce(client, begins);
		}
	}

	if (goes)
	{
		if (GetConVarBool(g_hRestart))
		{
			ServerCommand("mp_restartgame 1");
		}
		PrintToChatAll("%s The match is LIVE. Teams are locked.", TAG);
	}
	else if (warmsUp)
	{
		PrintToChatAll("%s Warm-up. Type \x04ready\x01 in chat when you are.", TAG);
	}
	return Plugin_Handled;
}

// hlz_match_end <matchId>
public Action Command_MatchEnd(int args)
{
	char arg[16];
	GetCmdArg(1, arg, sizeof(arg));
	if (g_iMatch && (args < 1 || StringToInt(arg) == g_iMatch))
	{
		EndMatch("The match is over. This server is open to everybody again.");
	}
	return Plugin_Handled;
}

// No news of the daemon: it stopped, or lost the server. The match is not held for ever.
public Action Timer_Watch(Handle timer)
{
	if (g_iMatch && GetTime() - g_iLastHeard > GetConVarInt(g_hTimeout))
	{
		LogMessage("Match %d: no news of the HLstatsZ daemon for %d seconds, given up", g_iMatch, GetTime() - g_iLastHeard);
		EndMatch("The match was given up (no news of HLstatsZ). This server is open to everybody again.");
	}
	return Plugin_Continue;
}

void EndMatch(const char[] message)
{
	LogMessage("Match %d: off", g_iMatch);
	g_iMatch    = 0;
	g_iState    = STATE_NONE;
	g_iCount[0] = 0;
	g_iCount[1] = 0;
	g_sClass[0] = '\0';
	g_sTitle[0] = '\0';
	RestoreGame();
	PrintToChatAll("%s %s", TAG, message);
}

// "371349,53517778" into numbers; "0" is nobody. Returns how many.
int ReadAccounts(const char[] list, int[] accounts, int max)
{
	char parts[MAX_SIDE][16];
	int found = ExplodeString(list, ",", parts, sizeof(parts), sizeof(parts[]));
	int count = 0;
	for (int i = 0; i < found && count < max; i++)
	{
		int account = StringToInt(parts[i]);
		if (account > 0)
		{
			accounts[count++] = account;
		}
	}
	return count;
}


/* ---------------------------------------------------------------------------------------------------------------
 * The game: what would end the map, move players or fill the teams is off while a match is on
 * ------------------------------------------------------------------------------------------------------------- */

void SaveGame()
{
	if (g_bSaved)
	{
		return;
	}
	for (int i = 0; i < sizeof(g_sGameCvars); i++)
	{
		g_sSaved[i][0] = '\0';
		Handle cvar = FindConVar(g_sGameCvars[i]);
		if (cvar != INVALID_HANDLE)
		{
			GetConVarString(cvar, g_sSaved[i], sizeof(g_sSaved[]));
		}
	}
	g_sHostname[0] = '\0';
	Handle hostname = FindConVar("hostname");
	if (hostname != INVALID_HANDLE)
	{
		GetConVarString(hostname, g_sHostname, sizeof(g_sHostname));
	}
	g_bSaved = true;
}

void ApplyGame()
{
	for (int i = 0; i < sizeof(g_sGameCvars); i++)
	{
		if (i == 0 && g_iState == STATE_LIVE)
		{
			continue;
		}
		Handle cvar = FindConVar(g_sGameCvars[i]);
		if (cvar != INVALID_HANDLE)
		{
			SetConVarInt(cvar, 0);
		}
	}
	// The name of the server: the title of the match
	Handle hostname = FindConVar("hostname");
	if (hostname != INVALID_HANDLE && g_sTitle[0] && GetConVarBool(g_hHostname))
	{
		SetConVarString(hostname, g_sTitle);
	}
}

void RestoreGame()
{
	if (!g_bSaved)
	{
		return;
	}
	for (int i = 0; i < sizeof(g_sGameCvars); i++)
	{
		Handle cvar = FindConVar(g_sGameCvars[i]);
		if (cvar != INVALID_HANDLE && g_sSaved[i][0])
		{
			SetConVarString(cvar, g_sSaved[i]);
		}
	}
	Handle hostname = FindConVar("hostname");
	if (hostname != INVALID_HANDLE && g_sHostname[0])
	{
		SetConVarString(hostname, g_sHostname);
	}
	g_bSaved = false;
}


/* ---------------------------------------------------------------------------------------------------------------
 * The players
 * ------------------------------------------------------------------------------------------------------------- */

// The game team a client plays the match on (2 or 3), or 0 for somebody who is not in it
int TeamOf(int client)
{
	if (IsFakeClient(client))
	{
		return 0;
	}
	int account = GetSteamAccountID(client, false);
	if (account <= 0)
	{
		return 0;
	}
	for (int side = 0; side < 2; side++)
	{
		for (int i = 0; i < g_iCount[side]; i++)
		{
			if (g_iAccounts[side][i] == account)
			{
				return side + 2;
			}
		}
	}
	return 0;
}

// Puts a client where the match has them: its players on their team, the others in the spectators (or out)
void Enforce(int client, bool tell)
{
	if (!g_iMatch || !IsClientInGame(client) || IsClientSourceTV(client) || IsClientReplay(client))
	{
		return;
	}

	int team = GetClientTeam(client);
	int want = TeamOf(client);

	if (!want)
	{
		if (IsFakeClient(client))
		{
			KickClient(client, "A match is played on this server");
			return;
		}
		if (!GetConVarBool(g_hSpectators))
		{
			KickClient(client, "This server is reserved for a match. Come back after it");
			return;
		}
		if (team > TEAM_SPEC)
		{
			ChangeClientTeam(client, TEAM_SPEC);
			tell = true;
		}
		if (tell)
		{
			PrintToChat(client, "%s You are not in this match: you can watch it.", TAG);
		}
		return;
	}

	if (team != want)
	{
		ChangeClientTeam(client, want);
		PrintToChat(client, "%s You play this match on \x04%s\x01.", TAG, want == 2 ? (g_bTF2 ? "RED" : "the Terrorists") : (g_bTF2 ? "BLU" : "the Counter-Terrorists"));
		if (g_bTF2)
		{
			if (!EnforceClass(client))
			{
				// No class yet: the game asks for one
				ShowVGUIPanel(client, want == 3 ? "class_blue" : "class_red");
			}
		}
	}
	else
	{
		EnforceClass(client);
	}
}

// Team Fortress 2: the class of the match. True when the client has (now) a class to play.
bool EnforceClass(int client)
{
	if (!g_bTFNatives || GetClientTeam(client) <= TEAM_SPEC)
	{
		return false;
	}
	TFClassType current = TF2_GetPlayerClass(client);
	if (!g_sClass[0])
	{
		return current != TFClass_Unknown;
	}
	TFClassType only = MatchClass();
	if (only == TFClass_Unknown)
	{
		return current != TFClass_Unknown;
	}
	if (current != only)
	{
		TF2_SetPlayerClass(client, only, false, true);
		TF2_RespawnPlayer(client);
		PrintToChat(client, "%s This match is \x04%s\x01 only.", TAG, g_sClass);
	}
	return true;
}

// The class of the match, from its name as HLstatsZ has it (hlstats_Roles.code)
TFClassType MatchClass()
{
	if (StrEqual(g_sClass, "heavyweapons", false) || StrEqual(g_sClass, "hwguy", false))
	{
		return TFClass_Heavy;
	}
	if (StrEqual(g_sClass, "demo", false))
	{
		return TFClass_DemoMan;
	}
	return TF2_GetClass(g_sClass);
}

public void OnClientPostAdminCheck(int client)
{
	if (!g_iMatch || IsFakeClient(client))
	{
		return;
	}

	bool player = TeamOf(client) != 0;
	if (!player && !GetConVarBool(g_hSpectators))
	{
		KickClient(client, "This server is reserved for a match. Come back after it");
		return;
	}

	// The server is full now: the last place is for a player of the match. Somebody who watches gives theirs.
	if (GetClientCount(false) >= MaxClients)
	{
		if (!player)
		{
			KickClient(client, "A match is played on this server and it is full. Come back after it");
			return;
		}
		int out = 0;
		float least = 0.0;
		for (int i = 1; i <= MaxClients; i++)
		{
			if (i == client || !IsClientInGame(i) || IsClientSourceTV(i) || IsClientReplay(i) || TeamOf(i))
			{
				continue;
			}
			if (IsFakeClient(i))
			{
				out = i;
				break;
			}
			if (GetUserFlagBits(i) & (ADMFLAG_ROOT|ADMFLAG_RESERVATION))
			{
				continue;
			}
			// The one who came last
			float since = GetClientTime(i);
			if (!out || since < least)
			{
				out   = i;
				least = since;
			}
		}
		if (out)
		{
			KickClient(out, "Your place was needed by a player of the match. Come back after it");
		}
	}
}

// A team is picked. The players of the match are on theirs already and stay; the others watch.
public Action Listener_JoinTeam(int client, const char[] command, int args)
{
	if (!g_iMatch || client < 1 || !IsClientInGame(client) || IsFakeClient(client))
	{
		return Plugin_Continue;
	}

	int want = TeamOf(client);
	if (!want)
	{
		char arg[16];
		GetCmdArg(1, arg, sizeof(arg));
		bool watch = StrEqual(command, "spectate", false) || StrEqual(arg, "spectate", false) || StrEqual(arg, "spectator", false) || StrEqual(arg, "1");
		if (watch && GetClientTeam(client) != TEAM_SPEC)
		{
			return Plugin_Continue;
		}
		Enforce(client, true);
		return Plugin_Handled;
	}

	if (GetClientTeam(client) == want)
	{
		PrintToChat(client, "%s Teams are locked for the match.", TAG);
	}
	else
	{
		Enforce(client, false);
	}
	return Plugin_Handled;
}

// Team Fortress 2: a class is picked
public Action Listener_JoinClass(int client, const char[] command, int args)
{
	if (!g_iMatch || !g_sClass[0] || !g_bTFNatives || client < 1 || !IsClientInGame(client) || !TeamOf(client))
	{
		return Plugin_Continue;
	}
	char arg[32];
	GetCmdArg(1, arg, sizeof(arg));
	TFClassType only = MatchClass();
	if (only == TFClass_Unknown || TF2_GetClass(arg) == only)
	{
		return Plugin_Continue;
	}
	if (TF2_GetPlayerClass(client) == only)
	{
		PrintToChat(client, "%s This match is \x04%s\x01 only.", TAG, g_sClass);
	}
	else
	{
		EnforceClass(client);
	}
	return Plugin_Handled;
}

// Whatever moved a player (the game, an admin, another plugin): looked at again a moment later
public Action Event_PlayerTeam(Handle event, const char[] name, bool dontBroadcast)
{
	if (g_iMatch && !GetEventBool(event, "disconnect"))
	{
		CreateTimer(0.1, Timer_Enforce, GetEventInt(event, "userid"), TIMER_FLAG_NO_MAPCHANGE);
	}
	return Plugin_Continue;
}

public Action Event_PlayerSpawn(Handle event, const char[] name, bool dontBroadcast)
{
	if (g_iMatch && g_sClass[0])
	{
		CreateTimer(0.1, Timer_Enforce, GetEventInt(event, "userid"), TIMER_FLAG_NO_MAPCHANGE);
	}
	return Plugin_Continue;
}

public Action Timer_Enforce(Handle timer, any userid)
{
	int client = GetClientOfUserId(userid);
	if (client > 0)
	{
		Enforce(client, false);
	}
	return Plugin_Stop;
}
