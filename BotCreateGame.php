<?php
// FAB-BOT: lobby shortcut for the headless bot. The real lobby (APIs/CreateGame.php +
// APIs/JoinGame.php) only accepts decks as deckbuilder links fetched from the internet,
// so this writes the same lobby files they write, from two deck files posted as JSON:
//   {"p1Deck": "<pNDeck.txt contents>", "p2Deck": "...", "firstPlayer": 1, "format": "cc", "seed": 42}
// "seed" (optional) seeds the opening shuffle (see Start.php); later shuffles are seeded
// by Talishar itself from a hash of the gamestate.
// Start the game afterwards with the normal Start.php?gameName=N&playerID=1.
// Disabled unless the server sets FAB_BOT_API=1.

include "HostFiles/Redirector.php";
include "Libraries/HTTPLibraries.php";
include_once "Libraries/SHMOPLibraries.php";
include_once "includes/functions.inc.php";
include_once "Libraries/FormatCodes.php";

header('Content-Type: application/json');
if (getenv("FAB_BOT_API") !== "1") {
  http_response_code(403);
  echo json_encode(["error" => "Bot API disabled (set FAB_BOT_API=1)."]);
  exit;
}

$body = json_decode(file_get_contents("php://input"), true) ?? [];
$p1DeckFile = $body["p1Deck"] ?? "";
$p2DeckFile = $body["p2Deck"] ?? "";
$firstPlayer = intval($body["firstPlayer"] ?? 1) == 2 ? 2 : 1;
$format = preg_replace('/[^a-z]/', '', $body["format"] ?? "cc");
foreach ([$p1DeckFile, $p2DeckFile] as $deckFile) {
  // Deck files hold only card IDs, spaces and line breaks.
  if ($deckFile === "" || !preg_match('/^[a-z0-9_ \r\n]+$/', $deckFile)) {
    http_response_code(400);
    echo json_encode(["error" => "Invalid deck file."]);
    exit;
  }
}

$gameName = GetGameCounter("./");
$gameDir = "./Games/$gameName/";
if (file_exists($gameDir) || !mkdir($gameDir, 0700, true)) {
  http_response_code(500);
  echo json_encode(["error" => "Game folder could not be created."]);
  exit;
}
file_put_contents($gameDir . "p1Deck.txt", $p1DeckFile);
file_put_contents($gameDir . "p2Deck.txt", $p2DeckFile);
copy($gameDir . "p1Deck.txt", $gameDir . "p1DeckOrig.txt");
copy($gameDir . "p2Deck.txt", $gameDir . "p2DeckOrig.txt");
file_put_contents($gameDir . "gamelog.txt", "");
if (isset($body["seed"])) file_put_contents($gameDir . "botSeed.txt", strval(intval($body["seed"])));

// Lobby state as JoinGame.php leaves it once both players have submitted: ready to start.
$p1Data = [1];
$p2Data = [2];
$gameStatus = 4; // $MGS_ReadyToStart
$visibility = "private";
$firstPlayerChooser = "1";
$p1Key = hash("sha256", random_bytes(16));
$p2Key = hash("sha256", random_bytes(16));
$p1uid = "Bot 1";
$p2uid = "Bot 2";
$p1id = "-";
$p2id = "-";
$gameDescription = "Bot game";
$hostIP = "";
$p1IsPatron = $p2IsPatron = "";
$p1DeckLink = $p2DeckLink = "";
$p1IsChallengeActive = $p2IsChallengeActive = "0";
$joinerIP = "";
$p1Matchups = $p2Matchups = [];
$p1deckbuilderID = $p2deckbuilderID = "";
$p1StartingHealth = "";
$p1ContentCreatorID = $p2ContentCreatorID = "";
$p1SideboardSubmitted = $p2SideboardSubmitted = "1";
$p1StartingEquipment = $p2StartingEquipment = new stdClass();
$p1IsAI = $p2IsAI = "0";
$gameGUID = GenerateGameGUID();
$p1EquipmentSubmitted = $p2EquipmentSubmitted = "1";
$openHands = "";

$gameFileHandler = fopen($gameDir . "GameFile.txt", "w");
include "MenuFiles/WriteGamefile.php";
WriteGameFile();

$now = round(microtime(true) * 1000);
WriteCache($gameName, "1!$now!$now!0!-1!$now!!!0!0!0!0!" . FormatCode($format) . "!$gameStatus!0!0");

echo json_encode([
  "gameName" => $gameName,
  "p1Key" => $p1Key,
  "p2Key" => $p2Key,
]);
