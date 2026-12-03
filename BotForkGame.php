<?php
// FAB-BOT: copy a game to a new game ID, for the headless bot's fork() over HTTP.
// POST {"gameName": N}. Copies every file in Games/N (gamestate.txt, GameFile.txt,
// deck files, logs) and the game's cache entries. Auth keys are copied unchanged.
// Disabled unless the server sets FAB_BOT_API=1.

include "HostFiles/Redirector.php";
include "Libraries/HTTPLibraries.php";
include_once "Libraries/SHMOPLibraries.php";

header('Content-Type: application/json');
if (getenv("FAB_BOT_API") !== "1") {
  http_response_code(403);
  echo json_encode(["error" => "Bot API disabled (set FAB_BOT_API=1)."]);
  exit;
}

$body = json_decode(file_get_contents("php://input"), true) ?? [];
$source = strval($body["gameName"] ?? "");
if (!IsGameNameValid($source) || !is_file("./Games/$source/gamestate.txt")) {
  http_response_code(400);
  echo json_encode(["error" => "No such game."]);
  exit;
}

$gameName = GetGameCounter("./");
$from = "./Games/$source/";
$to = "./Games/$gameName/";
if (file_exists($to) || !mkdir($to, 0700, true)) {
  http_response_code(500);
  echo json_encode(["error" => "Game folder could not be created."]);
  exit;
}
foreach (scandir($from) as $file) {
  if (is_file($from . $file) && !str_ends_with($file, ".lock")) copy($from . $file, $to . $file);
}
WriteCache($gameName, ReadCache($source));
WriteGamestateCache($gameName, file_get_contents($to . "gamestate.txt"));

echo json_encode(["gameName" => $gameName]);
