<?php
// FAB-BOT: headless, in-memory Talishar for the bot (fab-ai-bot, docs/engine.md).
//
// One long-lived PHP process. It loads the game logic once, then reads one JSON
// command per line on stdin and writes one JSON reply per line on stdout:
//   {"cmd":"new","p1Deck":"..","p2Deck":"..","firstPlayer":1,"seed":7}  -> {"ok":true,"game":"1","keys":{..}}
//   {"cmd":"state","game":"1","player":1}                             -> {"ok":true,"state":{..}}
//   {"cmd":"next","game":"1"}                                         -> {"ok":true,"player":p,"state":{..}}
//   {"cmd":"act","game":"1","player":1,"mode":27,"cardID":"0","buttonInput":"","chk":[],"submission":null}
//                                                                     -> {"ok":true,"reply":".."}
//   {"cmd":"fork","game":"1"}   -> {"ok":true,"game":"2"}   (copies every file of the game: strings)
//   {"cmd":"delete","game":"1"} -> {"ok":true}
//   {"cmd":"gamestate","game":"1"} -> {"ok":true,"gamestate":".."}
// Errors: {"ok":false,"error":".."}. Run: php BotCLI.php [--files]
//
// How it stays faithful to the HTTP engine:
// - Every file under Games/<id>/ (gamestate, undo backups, logs, deck files) lives in a
//   PHP array instead of on disk: a "file://" stream wrapper (FabBotFS) intercepts those
//   paths and passes every other path to the real filesystem. With --files they stay on
//   disk (Games/), which is the "CLI loop" speed step in docs/speed.md.
// - The shared-memory cache functions in Libraries/SHMOPLibraries.php defer to
//   $GLOBALS['FAB_BOT_STORE'] (FAB-BOT hooks there).
// - Actions and game starts run the real code of ProcessInput.php, ProcessInputAPI.php,
//   Libraries/GameFinalization.php and Start.php, transformed once at load (FabBotScript):
//   `exit` becomes `return`, top-level function definitions are hoisted and defined once,
//   and includes of ParseGamestate.php / StartEffects.php / GameFinalization.php are inlined.
// - Globals are restored to their post-load values before every command, so nothing
//   leaks between games or forks.
// This file must keep running at top level: the engine's scripts assume global scope.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', 'stderr');
ini_set('memory_limit', '2G');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
chdir(__DIR__);
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
putenv("FAB_BOT_API=1");  // bot-only engine paths (seeded opening shuffle in Start.php)
$fabUseMemory = !in_array('--files', $argv, true);

final class FabBotFS
{
  /** @var array<string, array<string, string>> game id => file name => content */
  public static array $files = [];
  public static array $cache = [];    // game id => lobby/update cache string (shmop in HTTP)
  public static array $gsCache = [];  // game id => gamestate cache string (shmop in HTTP)
  public $context;
  private ?string $game = null;
  private string $rel = '';
  private int $pos = 0;
  private bool $append = false;
  private $native = null;
  private array $dirList = [];

  static function register(): void
  {
    stream_wrapper_unregister('file');
    stream_wrapper_register('file', self::class);
  }

  static function native(callable $f)
  {
    stream_wrapper_restore('file');
    try { return $f(); } finally { self::register(); }
  }

  /** [game, relative name] for a path under Games/<id>/, else null. */
  static function key(string $path): ?array
  {
    if (str_starts_with($path, 'file://')) $path = substr($path, 7);
    if (!preg_match('#(?:^|/)Games/(\d+)(?:/+(.*))?$#', $path, $m)) return null;
    return [$m[1], rtrim($m[2] ?? '', '/')];
  }

  static function stat(int $mode, int $size): array
  {
    $now = time();
    $s = [0, 0, $mode, 1, 0, 0, 0, $size, $now, $now, $now, -1, -1];
    return $s + ['dev' => 0, 'ino' => 0, 'mode' => $mode, 'nlink' => 1, 'uid' => 0, 'gid' => 0, 'rdev' => 0,
      'size' => $size, 'atime' => $now, 'mtime' => $now, 'ctime' => $now, 'blksize' => -1, 'blocks' => -1];
  }

  function stream_open($path, $mode, $options, &$opened)
  {
    $k = self::key($path);
    if ($k === null || $k[1] === '') {
      $this->native = self::native(fn() => ($options & STREAM_REPORT_ERRORS) ? fopen($path, $mode, (bool)($options & STREAM_USE_PATH)) : @fopen($path, $mode, (bool)($options & STREAM_USE_PATH)));
      return $this->native !== false;
    }
    [$g, $rel] = $k;
    if (!isset(self::$files[$g])) return false;
    $exists = isset(self::$files[$g][$rel]);
    switch ($mode[0]) {
      case 'r': if (!$exists) return false; break;
      case 'w': self::$files[$g][$rel] = ''; break;
      case 'x': if ($exists) return false; self::$files[$g][$rel] = ''; break;
      case 'a': $this->append = true; // fall through
      case 'c': if (!$exists) self::$files[$g][$rel] = ''; break;
      default: return false;
    }
    $this->game = $g;
    $this->rel = $rel;
    $this->pos = $this->append ? strlen(self::$files[$g][$rel]) : 0;
    return true;
  }

  function stream_read($count)
  {
    if ($this->native) return fread($this->native, $count);
    $out = substr(self::$files[$this->game][$this->rel] ?? '', $this->pos, $count);
    $this->pos += strlen($out);
    return $out;
  }

  function stream_write($data)
  {
    if ($this->native) return fwrite($this->native, $data);
    $cur = &self::$files[$this->game][$this->rel];
    $cur ??= '';
    if ($this->append) $this->pos = strlen($cur);
    if ($this->pos > strlen($cur)) $cur = str_pad($cur, $this->pos, "\0");
    $cur = substr($cur, 0, $this->pos) . $data . substr($cur, $this->pos + strlen($data));
    $this->pos += strlen($data);
    return strlen($data);
  }

  function stream_eof() { return $this->native ? feof($this->native) : $this->pos >= strlen(self::$files[$this->game][$this->rel] ?? ''); }
  function stream_tell() { return $this->native ? ftell($this->native) : $this->pos; }
  function stream_flush() { return $this->native ? fflush($this->native) : true; }
  function stream_lock($op) { return $this->native ? flock($this->native, $op) : true; }
  function stream_set_option($option, $arg1, $arg2) { return false; }
  function stream_close() { if ($this->native) fclose($this->native); }

  function stream_seek($offset, $whence)
  {
    if ($this->native) return fseek($this->native, $offset, $whence) === 0;
    $len = strlen(self::$files[$this->game][$this->rel] ?? '');
    $p = match ($whence) { SEEK_SET => $offset, SEEK_CUR => $this->pos + $offset, SEEK_END => $len + $offset };
    if ($p < 0) return false;
    $this->pos = $p;
    return true;
  }

  function stream_truncate($size)
  {
    if ($this->native) return ftruncate($this->native, $size);
    $cur = &self::$files[$this->game][$this->rel];
    $cur = strlen($cur) >= $size ? substr($cur, 0, $size) : str_pad($cur, $size, "\0");
    return true;
  }

  function stream_stat()
  {
    if ($this->native) return fstat($this->native);
    return self::stat(0100666, strlen(self::$files[$this->game][$this->rel] ?? ''));
  }

  function url_stat($path, $flags)
  {
    $k = self::key($path);
    if ($k === null) {
      return self::native(fn() => ($flags & STREAM_URL_STAT_QUIET) || !($flags & STREAM_URL_STAT_LINK) ? @stat($path) : lstat($path));
    }
    [$g, $rel] = $k;
    if (!isset(self::$files[$g])) return false;
    if ($rel === '') return self::stat(040777, 0);
    if (!isset(self::$files[$g][$rel])) return false;
    return self::stat(0100666, strlen(self::$files[$g][$rel]));
  }

  function unlink($path)
  {
    $k = self::key($path);
    if ($k === null) return self::native(fn() => unlink($path));
    if (!isset(self::$files[$k[0]][$k[1]])) return false;
    unset(self::$files[$k[0]][$k[1]]);
    return true;
  }

  function rename($from, $to)
  {
    $a = self::key($from);
    $b = self::key($to);
    if ($a === null && $b === null) return self::native(fn() => rename($from, $to));
    if ($a === null || $b === null || !isset(self::$files[$a[0]][$a[1]]) || !isset(self::$files[$b[0]])) return false;
    self::$files[$b[0]][$b[1]] = self::$files[$a[0]][$a[1]];
    unset(self::$files[$a[0]][$a[1]]);
    return true;
  }

  function mkdir($path, $mode, $options)
  {
    $k = self::key($path);
    if ($k === null) return self::native(fn() => mkdir($path, $mode, (bool)($options & STREAM_MKDIR_RECURSIVE)));
    if ($k[1] !== '' || isset(self::$files[$k[0]])) return false;
    self::$files[$k[0]] = [];
    return true;
  }

  function rmdir($path, $options)
  {
    $k = self::key($path);
    if ($k === null) return self::native(fn() => rmdir($path));
    if ($k[1] !== '' || !empty(self::$files[$k[0]])) return false;
    unset(self::$files[$k[0]]);
    return true;
  }

  function stream_metadata($path, $option, $value)
  {
    $k = self::key($path);
    if ($k === null) {
      return self::native(fn() => match ($option) {
        STREAM_META_TOUCH => touch($path, ...array_filter((array)$value)),
        STREAM_META_ACCESS => chmod($path, $value),
        default => true,
      });
    }
    if ($option === STREAM_META_TOUCH) {
      if (!isset(self::$files[$k[0]])) return false;
      self::$files[$k[0]][$k[1]] ??= '';
    }
    return true;
  }

  function dir_opendir($path, $options)
  {
    $k = self::key($path);
    if ($k === null) {
      $list = self::native(fn() => @scandir($path));
      if ($list === false) return false;
      $this->dirList = $list;
      return true;
    }
    if ($k[1] !== '' || !isset(self::$files[$k[0]])) return false;
    $this->dirList = array_merge(['.', '..'], array_keys(self::$files[$k[0]]));
    return true;
  }

  function dir_readdir() { $v = current($this->dirList); next($this->dirList); return $v === false ? false : (string)$v; }
  function dir_rewinddir() { reset($this->dirList); return true; }
  function dir_closedir() { return true; }

  // Shared-memory cache replacements (called from Libraries/SHMOPLibraries.php).
  function writeCache($name, $data) { if ($name != 0) self::$cache[(string)$name] = trim($data); }
  function shmopReadCache($name) { $v = self::$cache[(string)$name] ?? null; return $v === null ? '' : serialize($v); }
  function writeGamestateCache($name, $data) { if ($name != 0) self::$gsCache[(string)$name] = trim($data); }
  function readGamestateCache($name) { return self::$gsCache[(string)$name] ?? ''; }
  function deleteCache($name) { unset(self::$cache[(string)$name], self::$gsCache[(string)$name]); }
}

final class FabBotScript
{
  /**
   * Turn a request script (or the part between two marker strings) into code that can be
   * eval'd once per command at top level: `exit;` -> `return;`, top-level named functions
   * are cut out (returned separately, to define once), and `include "X"` of a file in
   * $inline is replaced by the given code.
   * @return array{0:string,1:string} [body, functions]
   */
  static function load(string $file, ?string $from = null, ?string $to = null, array $inline = []): array
  {
    $src = file_get_contents($file);
    if ($from !== null) {
      $i = strpos($src, $from);
      if ($i === false) throw new RuntimeException("$file: marker not found: $from");
      $src = substr($src, $i);
    }
    if ($to !== null) {
      $j = strpos($src, $to);
      if ($j === false) throw new RuntimeException("$file: marker not found: $to");
      $src = substr($src, 0, $j);
    }
    if (!str_starts_with(ltrim($src), '<?php')) $src = "<?php\n" . $src;
    $t = token_get_all($src);
    $n = count($t);
    $body = '';
    $funcs = '';
    $depth = 0;
    for ($i = 0; $i < $n; $i++) {
      $tok = $t[$i];
      $id = is_array($tok) ? $tok[0] : null;
      $text = is_array($tok) ? $tok[1] : $tok;
      if ($id === T_OPEN_TAG || $id === T_CLOSE_TAG) continue;
      if ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) $depth++;
      if ($text === '}') $depth--;
      if ($id === T_FUNCTION && $depth === 0 && self::nextIs($t, $i, T_STRING)) {
        // Cut the whole named function: up to its matching closing brace.
        $fn = '';
        $d = 0;
        $started = false;
        for (; $i < $n; $i++) {
          $x = is_array($t[$i]) ? $t[$i][1] : $t[$i];
          $fn .= $x;
          if ($x === '{' || (is_array($t[$i]) && in_array($t[$i][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $d++; $started = true; }
          if ($x === '}') { $d--; if ($started && $d === 0) break; }
        }
        $funcs .= $fn . "\n";
        continue;
      }
      if ($id === T_EXIT) {
        $k = self::skipWs($t, $i + 1);
        if (($t[$k] ?? null) !== ';') throw new RuntimeException("$file: exit with arguments is not supported");
        $body .= 'return';
        continue;
      }
      if (in_array($id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
        $k = self::skipWs($t, $i + 1);
        $semi = self::skipWs($t, $k + 1);
        if (is_array($t[$k] ?? null) && $t[$k][0] === T_CONSTANT_ENCAPSED_STRING && ($t[$semi] ?? null) === ';') {
          $target = basename(trim($t[$k][1], "'\""));
          if (isset($inline[$target])) {
            $body .= $inline[$target];
            $i = $semi;
            continue;
          }
        }
      }
      $body .= $text;
    }
    return [$body, $funcs];
  }

  private static function skipWs(array $t, int $i): int
  {
    while (isset($t[$i]) && is_array($t[$i]) && in_array($t[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) $i++;
    return $i;
  }

  private static function nextIs(array $t, int $i, int $id): bool
  {
    $k = self::skipWs($t, $i + 1);
    return is_array($t[$k] ?? null) && $t[$k][0] === $id;
  }
}

// ---- Load the engine once (what ProcessInput.php, ProcessInputAPI.php, GetNextTurn.php and Start.php include).
ob_start();
include "WriteLog.php";
include "GameLogic.php";
include "GameTerms.php";
include "HostFiles/Redirector.php";
include_once "Libraries/SHMOPLibraries.php";
include "Libraries/StatFunctions.php";
include "Libraries/UILibraries.php";
include "Libraries/PlayerSettings.php";
include "Libraries/NetworkingLibraries.php";
include "Libraries/CacheLibraries.php";
include_once "Libraries/GameHealthLog.php";
include_once "includes/MetafyHelper.php";
include "AI/CombatDummy.php";
include "Libraries/HTTPLibraries.php";
include_once "Libraries/ReplayLibraries.php";
require_once "Libraries/CoreLibraries.php";
// FAB-BOT: what ParseGamestate.php requires; `state` on an imported game can come before any parse.
require_once "Libraries/GamestateCompatibility.php";
require_once "Constants.php";
require_once "Libraries/HandInstanceIDs.php";
include_once "./includes/dbh.inc.php";
include_once "./includes/functions.inc.php";
include_once "APIKeys/APIKeys.php";
include_once "./Libraries/ValidationLibraries.php";
include_once "./Assets/patreon-php-master/src/PatreonDictionary.php";
include_once "./Assets/MetafyDictionary.php";
include_once "./AccountFiles/AccountSessionAPI.php";
include_once "Libraries/FriendLibraries.php";
include_once "BuildGameState.php";
include_once "BuildPlayerInputPopup.php";
include_once "MenuFiles/StartHelper.php";
include_once "MenuFiles/WriteGamefile.php";
include_once "Libraries/FormatCodes.php";
include_once "Libraries/RematchLibraries.php";
ob_end_clean();

$fabWriteGamestate = FabBotScript::load("WriteGamestate.php")[0];
[$fabParseBody, $fabParseFuncs] = FabBotScript::load("ParseGamestate.php");
eval($fabParseFuncs);
$fabInline = ['ParseGamestate.php' => "{ $fabParseBody }", 'WriteGamestate.php' => "{ $fabWriteGamestate }"];
[$fabFinalize] = FabBotScript::load("Libraries/GameFinalization.php", null, null, $fabInline);
$fabInline['GameFinalization.php'] = "{ $fabFinalize }";
[$fabStartEffects, $fabStartFuncs] = FabBotScript::load("StartEffects.php", null, null, $fabInline);
eval($fabStartFuncs);
$fabInline['StartEffects.php'] = "{ $fabStartEffects }";
// Start.php from game-state creation to the game file write (before its cookie/JSON reply).
[$fabStart] = FabBotScript::load("Start.php", "//Initialize global variables", "// Set enhanced auth key cookie", $fabInline);
// ProcessInput.php from after its parse/replay handling to the end (input, finalization).
[$fabInput] = FabBotScript::load("ProcessInput.php", '$isProcessInput = true;', null, $fabInline);
// ProcessInputAPI.php's JSON-input modes (Opt 107, trigger order 109, ...) and finalization.
[$fabInputAPI, $fabInputAPIFuncs] = FabBotScript::load("ProcessInputAPI.php", '$otherPlayer = 3 - $currentPlayer;', null, $fabInline);
eval($fabInputAPIFuncs);
foreach (['fabStart', 'fabInput', 'fabInputAPI'] as $fabName) {
  // The request scripts cap themselves at 1 s of CPU; that would kill this long-lived process.
  $$fabName = str_replace(["@set_time_limit(1);", "@ini_set('max_execution_time', '1');"], "", $$fabName);
}
// FAB-BOT: the per-action scripts run from files with `include`, not `eval`: with opcache on
// (memory_backend.py starts PHP with it) an included file is compiled once, while eval
// recompiled the whole of ProcessInput.php on every action. Same global scope either way.
function FabScriptFile(string $name, string $code): string
{
  $f = sys_get_temp_dir() . "/fabbot-" . getmypid() . "-$name.php";
  file_put_contents($f, "<?php " . str_replace('__DIR__', var_export(__DIR__, true), $code));
  register_shutdown_function(fn() => @unlink($f));
  return $f;
}
$fabInputFile = FabScriptFile("input", $fabInput);
$fabInputAPIFile = FabScriptFile("inputapi", $fabInputAPI);

if ($fabUseMemory) {
  $GLOBALS['FAB_BOT_STORE'] = new FabBotFS();
  FabBotFS::register();
}
$fabNextId = 1;
$fabFileGames = [];  // --files mode: game ids created by this process, to delete on exit

function FabNewGameId(): string
{
  global $fabNextId, $fabUseMemory;
  // In --files mode ids must not collide with the web server's games.
  if (!$fabUseMemory) return (string)GetGameCounter("./");
  return (string)$fabNextId++;
}

function FabCopyGame(string $from, string $to): void
{
  global $fabUseMemory;
  if ($fabUseMemory) {
    FabBotFS::$files[$to] = FabBotFS::$files[$from];  // PHP strings are copy-on-write: cheap
    if (isset(FabBotFS::$cache[$from])) FabBotFS::$cache[$to] = FabBotFS::$cache[$from];
    if (isset(FabBotFS::$gsCache[$from])) FabBotFS::$gsCache[$to] = FabBotFS::$gsCache[$from];
    return;
  }
  mkdir("./Games/$to", 0700, true);
  foreach (scandir("./Games/$from") as $f) {
    if (is_file("./Games/$from/$f") && !str_ends_with($f, ".lock")) copy("./Games/$from/$f", "./Games/$to/$f");
  }
  WriteCache($to, ReadCache($from));
  WriteGamestateCache($to, ReadGamestateCache($from));
}

function FabDeleteGame(string $game): void
{
  global $fabUseMemory;
  DeleteCache($game);
  if ($fabUseMemory) { unset(FabBotFS::$files[$game]); return; }
  if (!is_dir("./Games/$game")) return;
  foreach (scandir("./Games/$game") as $f) if (is_file("./Games/$game/$f")) unlink("./Games/$game/$f");
  @rmdir("./Games/$game");
}

function FabKeys(string $game): array
{
  $lines = explode("\r\n", file_get_contents("./Games/$game/GameFile.txt"));
  return ["1" => $lines[7] ?? "", "2" => $lines[8] ?? ""];
}

function FabState(string $game, int $player): array
{
  global $gameName, $playerID;  // BuildGameStateResponse also reads the global $playerID, as GetNextTurn.php sets it
  $gameName = $game;
  $playerID = $player;
  $keys = FabKeys($game);
  $session = ['userLoggedIn' => false, 'userName' => null, 'displayName' => null, 'isPvtVoidPatron' => false,
    'patreonCampaigns' => [], 'friendList' => [], 'friendSet' => [], 'viewerColorblindMode' => false];
  $r = BuildGameStateResponse($game, $player, $keys[(string)$player], $session, true, false, ReadCacheArray($game));
  if (is_string($r)) throw new RuntimeException($r);
  // Same bytes as GetNextTurn.php's json_encode.
  return json_decode(json_encode($r, JSON_INVALID_UTF8_SUBSTITUTE), true);
}

function FabCurrentPlayer(string $game): int
{
  $lines = explode("\r\n", FabBotFS::$gsCache[$game] ?? file_get_contents("./Games/$game/gamestate.txt"));
  return intval($lines[40] ?? 1);
}

register_shutdown_function(function () {
  global $fabFileGames;
  foreach ($fabFileGames as $g => $_) FabDeleteGame((string)$g);
  $e = error_get_last();
  if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
    fwrite(STDOUT, json_encode(["ok" => false, "fatal" => true, "error" => $e['message'] . " at " . $e['file'] . ":" . $e['line']]) . "\n");
  }
});

// Globals as they are right after loading: restored before every command.
$fabBaseGlobals = $GLOBALS;
unset($fabBaseGlobals['GLOBALS'], $fabBaseGlobals['fabBaseGlobals']);
$fabKeep = ['fabNextId', 'fabFileGames', 'fabBaseGlobals', 'fabCmd', 'fabLine', 'fabKeep', 'fabReply', '_SERVER', '_GET', '_POST', 'argv', 'argc'];

$fabCpus = intval(trim((string)@shell_exec("nproc 2>/dev/null"))) ?: 1;  // cores this engine can use
fwrite(STDOUT, json_encode(["ok" => true, "ready" => true, "memory" => $fabUseMemory, "php" => PHP_VERSION, "cpus" => $fabCpus]) . "\n");

// Reset every global to its post-load value (step 20 of the plan: no leaks between games).
// FAB-BOT: a function so "act" with "next" can reset again before building the next state.
function FabResetGlobals(): void
{
  global $fabBaseGlobals, $fabKeep;
  foreach (array_keys($GLOBALS) as $k) {
    if ($k !== 'GLOBALS' && !array_key_exists($k, $fabBaseGlobals) && !in_array($k, $fabKeep, true)) unset($GLOBALS[$k]);
  }
  foreach ($fabBaseGlobals as $k => $v) {
    if (!in_array($k, $fabKeep, true)) $GLOBALS[$k] = $v;
  }
}

while (($fabLine = fgets(STDIN)) !== false) {
  if (trim($fabLine) === '') continue;
  FabResetGlobals();
  $fabReply = ["ok" => true];
  try {
    $fabCmd = json_decode($fabLine, true, 512, JSON_THROW_ON_ERROR);
    switch ($fabCmd["cmd"] ?? "") {
      case "ping":
        break;

      case "new":
        $gameName = FabNewGameId();
        if (!$fabUseMemory) $fabFileGames[$gameName] = true;
        $gameDir = "./Games/$gameName/";
        mkdir($gameDir, 0700, true);
        foreach (["p1Deck" => "p1Deck.txt", "p2Deck" => "p2Deck.txt"] as $fabK => $fabF) {
          if (!preg_match('/^[a-z0-9_ \r\n]+$/', $fabCmd[$fabK] ?? "")) throw new RuntimeException("Invalid deck file.");
          file_put_contents($gameDir . $fabF, $fabCmd[$fabK]);
        }
        copy($gameDir . "p1Deck.txt", $gameDir . "p1DeckOrig.txt");
        copy($gameDir . "p2Deck.txt", $gameDir . "p2DeckOrig.txt");
        file_put_contents($gameDir . "gamelog.txt", "");
        if (isset($fabCmd["seed"])) file_put_contents($gameDir . "botSeed.txt", strval(intval($fabCmd["seed"])));  // read by Start.php
        // Lobby as BotCreateGame.php leaves it.
        $p1Data = [1]; $p2Data = [2];
        $gameStatus = 4;
        $format = preg_replace('/[^a-z]/', '', $fabCmd["format"] ?? "cc");
        $visibility = "private";
        $firstPlayerChooser = "1";
        $firstPlayer = intval($fabCmd["firstPlayer"] ?? 1) == 2 ? 2 : 1;
        $p1Key = hash("sha256", random_bytes(16));
        $p2Key = hash("sha256", random_bytes(16));
        $p1uid = "Bot 1"; $p2uid = "Bot 2"; $p1id = "-"; $p2id = "-";
        $gameDescription = "Bot game"; $hostIP = ""; $p1IsPatron = $p2IsPatron = "";
        $p1DeckLink = $p2DeckLink = ""; $p1IsChallengeActive = $p2IsChallengeActive = "0"; $joinerIP = "";
        $p1Matchups = $p2Matchups = []; $p1deckbuilderID = $p2deckbuilderID = ""; $p1StartingHealth = "";
        $p1ContentCreatorID = $p2ContentCreatorID = ""; $p1SideboardSubmitted = $p2SideboardSubmitted = "1";
        $p1StartingEquipment = $p2StartingEquipment = new stdClass(); $p1IsAI = $p2IsAI = "0";
        $gameGUID = GenerateGameGUID(); $p1EquipmentSubmitted = $p2EquipmentSubmitted = "1"; $openHands = "";
        $gameFileHandler = fopen($gameDir . "GameFile.txt", "w");
        WriteGameFile();
        $fabNow = round(microtime(true) * 1000);
        WriteCache($gameName, "1!$fabNow!$fabNow!0!-1!$fabNow!!!0!0!0!0!" . FormatCode($format) . "!$gameStatus!0!0");
        // Start.php: game file parse, then its game-creation code.
        $playerID = 1;
        include "MenuFiles/ParseGamefile.php";
        ob_start();
        eval($fabStart);
        ob_end_clean();
        $fabReply["game"] = $gameName;
        $fabReply["keys"] = FabKeys($gameName);
        break;

      case "act":
        $gameName = (string)$fabCmd["game"];
        if (!isset(FabBotFS::$files[$gameName]) && !is_file("./Games/$gameName/gamestate.txt")) throw new RuntimeException("No such game.");
        $playerID = intval($fabCmd["player"]);
        $mode = intval($fabCmd["mode"]);
        $authKey = FabKeys($gameName)[(string)$playerID];
        $filename = "./Games/$gameName/gamestate.txt";
        $filepath = "./Games/$gameName/";
        ob_start();
        if (isset($fabCmd["submission"])) {
          // ProcessInputAPI.php: JSON body {gameName, playerID, authKey, mode, submission}.
          $submission = json_decode(json_encode($fabCmd["submission"]));
          ParseGamestate();
          $replayCommandCountBefore = IsReplay() ? 0 : ReplayCommandCount($filepath . "commandfile.txt");
          include $fabInputAPIFile;
        } else {
          // ProcessInput.php: query string parameters, validated as there.
          $buttonInput = sanitizeString((string)($fabCmd["buttonInput"] ?? ""));
          $cardID = sanitizeString((string)($fabCmd["cardID"] ?? ""));
          if (!empty($cardID) && !validateCardID($cardID)) throw new RuntimeException("Invalid card ID.");
          $chkInput = array_values(array_filter(array_map(fn($c) => sanitizeString((string)$c), $fabCmd["chk"] ?? []), fn($c) => $c !== ""));
          $chkCount = count($fabCmd["chk"] ?? []);
          $numMode = 0;
          $inputText = "";
          $numPass = 0;
          ParseGamestate();
          $replayCommandCountBefore = IsReplay() ? 0 : ReplayCommandCount($filepath . "commandfile.txt");
          $isReplayAdvance = false;
          $replayUndoHasRecordedResponse = false;
          include $fabInputFile;
        }
        FlushLogBuffer();
        $fabReply["reply"] = ob_get_clean();
        if (!empty($fabCmd["next"])) {
          // FAB-BOT: also answer the "next" that always follows an action, saving a round trip;
          // globals are reset first, so the state is built exactly as a separate "next" builds it.
          FabResetGlobals();
          $fabReply["player"] = FabCurrentPlayer((string)$fabCmd["game"]);
          $fabReply["state"] = FabState((string)$fabCmd["game"], $fabReply["player"]);
        }
        break;

      case "state":
        $fabReply["state"] = FabState((string)$fabCmd["game"], intval($fabCmd["player"]));
        break;

      case "next":
        $fabG = (string)$fabCmd["game"];
        $fabP = FabCurrentPlayer($fabG);
        $fabReply["player"] = $fabP;
        $fabReply["state"] = FabState($fabG, $fabP);
        break;

      case "fork":
        $fabTo = FabNewGameId();
        if (!$fabUseMemory) $fabFileGames[$fabTo] = true;
        FabCopyGame((string)$fabCmd["game"], $fabTo);
        $fabReply["game"] = $fabTo;
        break;

      case "import":
        // FAB-BOT: copy a game the web server is running (its Games/<id>/ folder and shared-memory
        // caches) into a new in-memory game, so a bot playing over HTTP can search it on forks.
        if (!$fabUseMemory) throw new RuntimeException("import needs the in-memory mode.");
        $fabFrom = (string)intval($fabCmd["game"]);
        $fabTo = FabNewGameId();
        FabBotFS::native(function () use ($fabFrom, $fabTo) {
          $dir = __DIR__ . "/Games/$fabFrom";
          if (!is_dir($dir)) throw new RuntimeException("No game $fabFrom on disk.");
          FabBotFS::$files[$fabTo] = [];
          foreach (scandir($dir) as $f) {
            if (is_file("$dir/$f") && !str_ends_with($f, ".lock")) FabBotFS::$files[$fabTo][$f] = file_get_contents("$dir/$f");
          }
        });
        $fabStore = $GLOBALS['FAB_BOT_STORE'];
        unset($GLOBALS['FAB_BOT_STORE']);  // read the web server's real shared memory
        try { $fabLobby = ReadCache($fabFrom); $fabGs = ReadGamestateCache($fabFrom); }
        finally { $GLOBALS['FAB_BOT_STORE'] = $fabStore; }
        if ($fabLobby !== "" && $fabLobby !== false) WriteCache($fabTo, $fabLobby);
        if ($fabGs !== "" && $fabGs !== false) WriteGamestateCache($fabTo, $fabGs);
        $fabReply["game"] = $fabTo;
        break;

      case "redeal":
        // FAB-BOT: determinization for search. Shuffle a player's hidden cards (hand, if asked, plus
        // the deck except its known bottom `bottom` cards) with `seed` and deal the same counts back,
        // so a fork holds one plausible guess of what that player could have.
        $gameName = (string)$fabCmd["game"];
        if (!isset(FabBotFS::$files[$gameName]) && !is_file("./Games/$gameName/gamestate.txt")) throw new RuntimeException("No such game.");
        $filename = "./Games/$gameName/gamestate.txt";
        $fabP = intval($fabCmd["player"]) == 2 ? 2 : 1;
        ParseGamestate();
        $fabHand = &${"p{$fabP}Hand"};
        $fabDeck = &${"p{$fabP}Deck"};
        $fabWithHand = !empty($fabCmd["hand"]);
        $fabBottom = max(0, min(count($fabDeck), intval($fabCmd["bottom"] ?? 0)));
        $fabTop = array_slice($fabDeck, 0, count($fabDeck) - $fabBottom);
        $fabPool = array_merge($fabWithHand ? $fabHand : [], $fabTop);
        mt_srand(intval($fabCmd["seed"] ?? 0));
        for ($fabI = count($fabPool) - 1; $fabI > 0; --$fabI) {
          $fabJ = mt_rand(0, $fabI);
          [$fabPool[$fabI], $fabPool[$fabJ]] = [$fabPool[$fabJ], $fabPool[$fabI]];
        }
        if ($fabWithHand) $fabHand = array_slice($fabPool, 0, count($fabHand));
        $fabDeck = array_merge(array_slice($fabPool, $fabWithHand ? count($fabHand) : 0), array_slice($fabDeck, count($fabDeck) - $fabBottom));
        unset($fabHand, $fabDeck);
        eval($fabWriteGamestate);
        break;

      case "sethealth":
        // FAB-BOT: set a player's life in a fork, so a search can play a lethal turn to its end and
        // count its total damage (the game would otherwise end at 0, mid-turn).
        $gameName = (string)$fabCmd["game"];
        if (!isset(FabBotFS::$files[$gameName]) && !is_file("./Games/$gameName/gamestate.txt")) throw new RuntimeException("No such game.");
        $filename = "./Games/$gameName/gamestate.txt";
        ParseGamestate();
        $playerHealths[intval($fabCmd["player"]) == 2 ? 1 : 0] = intval($fabCmd["health"]);
        eval($fabWriteGamestate);
        break;

      case "export":
        // FAB-BOT: a game's files and caches as one string, for `load` in another engine process
        // (Phase 3 runs its guesses of the hidden cards in parallel).
        if (!$fabUseMemory) throw new RuntimeException("export needs the in-memory mode.");
        $fabG = (string)$fabCmd["game"];
        if (!isset(FabBotFS::$files[$fabG])) throw new RuntimeException("No such game.");
        $fabReply["blob"] = base64_encode(serialize([FabBotFS::$files[$fabG], FabBotFS::$cache[$fabG] ?? null, FabBotFS::$gsCache[$fabG] ?? null]));
        break;

      case "load":
        // FAB-BOT: a new game from an `export` blob.
        if (!$fabUseMemory) throw new RuntimeException("load needs the in-memory mode.");
        $fabData = unserialize(base64_decode((string)$fabCmd["blob"], true), ["allowed_classes" => false]);
        if (!is_array($fabData) || count($fabData) != 3 || !is_array($fabData[0])) throw new RuntimeException("Bad blob.");
        $fabTo = FabNewGameId();
        FabBotFS::$files[$fabTo] = $fabData[0];
        if ($fabData[1] !== null) FabBotFS::$cache[$fabTo] = $fabData[1];
        if ($fabData[2] !== null) FabBotFS::$gsCache[$fabTo] = $fabData[2];
        $fabReply["game"] = $fabTo;
        break;

      case "delete":
        FabDeleteGame((string)$fabCmd["game"]);
        unset($fabFileGames[(string)$fabCmd["game"]]);
        break;

      case "gamestate":
        $fabReply["gamestate"] = file_get_contents("./Games/" . $fabCmd["game"] . "/gamestate.txt");
        break;

      default:
        throw new RuntimeException("Unknown command.");
    }
  } catch (Throwable $fabE) {
    while (ob_get_level() > 0) ob_end_clean();
    $fabReply = ["ok" => false, "error" => get_class($fabE) . ": " . $fabE->getMessage() . " at " . basename($fabE->getFile()) . ":" . $fabE->getLine()];
  }
  fwrite(STDOUT, json_encode($fabReply, JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
}
