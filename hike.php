<?php
// Registration for the free Discover Your Wild Self Hike (Kennemerduinen).
// - GET  hike.php?status=1  -> JSON {"left": n, "max": 15} for the page's "places left" line
// - POST                    -> registers: Notion (Hike Registrations + Leads / Participants), Sender newsletter,
//                              e-mail to Rick, confirmation e-mail to the participant.
// Above MAX registrations, new sign-ups go on the waiting list.
// Keys: notion-config.php and sender-config.php (preferably one folder ABOVE public_html). Nothing is stored on the server.

const MAX_PLACES = 15;
const EVENT_NAME = 'DYWS Hike 20 Dec 2026';
const HIKE_DB    = '42cfe77e09978164968dd43ba776f211';
const LEADS_DB   = '83d7d8086cc047aeb4b3a404c6a63ead';
const RICK       = 'hello@discoveryourwildself.com';

function cfg($file) {
  foreach ([dirname(__DIR__) . '/' . $file, __DIR__ . '/' . $file] as $f) { if (is_file($f)) { return include $f; } }
  return null;
}
function notion($token, $method, $path, $body = null) {
  $ch = curl_init('https://api.notion.com/v1/' . $path);
  $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Notion-Version: 2022-06-28', 'Content-Type: application/json']];
  if ($body !== null) { $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE); }
  curl_setopt_array($ch, $opt);
  $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return [$code, json_decode((string)$res, true)];
}
// Number of confirmed (not waiting-list, not cancelled) registrations, or null if Notion can't be reached.
function registered_count($token) {
  $n = 0; $cursor = null;
  do {
    $q = ['filter' => ['and' => [
      ['property' => 'Event', 'select' => ['equals' => EVENT_NAME]],
      ['property' => 'Status', 'select' => ['equals' => 'Registered']],
    ]], 'page_size' => 100];
    if ($cursor) { $q['start_cursor'] = $cursor; }
    [$c, $r] = notion($token, 'POST', 'databases/' . HIKE_DB . '/query', $q);
    if ($c !== 200) { return null; }
    $n += count($r['results'] ?? []);
    $cursor = !empty($r['has_more']) ? ($r['next_cursor'] ?? null) : null;
  } while ($cursor);
  return $n;
}

$ncfg  = cfg('notion-config.php');
$token = (is_array($ncfg) && !empty($ncfg['token'])) ? $ncfg['token'] : null;

// ---------- places left (for the page) ----------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['status'])) {
  header('Content-Type: application/json'); header('Cache-Control: no-store, max-age=0');
  $n = $token ? registered_count($token) : null;
  echo json_encode($n === null ? ['left' => null, 'max' => MAX_PLACES] : ['left' => max(0, MAX_PLACES - $n), 'max' => MAX_PLACES]);
  exit;
}

$nl   = (($_POST['lang'] ?? '') === 'nl');
$page = $nl ? '/nl/wandeling/' : '/hike/';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: ' . $page); exit; }

$clean = function($k, $max = 200) {
  $v = trim(preg_replace('/[\r\n\t]+/', ' ', strip_tags((string)($_POST[$k] ?? ''))));
  return mb_substr($v, 0, $max);
};
$trap  = trim((string)($_POST['website'] ?? ''));
$email = filter_input(INPUT_POST, 'email', FILTER_VALIDATE_EMAIL);
$first = $clean('first_name', 60); $last = $clean('last_name', 80);
$phone = $clean('phone', 40);
$intention = trim(mb_substr(strip_tags((string)($_POST['intention'] ?? '')), 0, 1500));
$curious   = ($_POST['botswana'] ?? '') === 'yes';
if ($trap !== '') { header('Location: ' . $page . '?registered=1#register'); exit; }   // bot: pretend success
if (!$email || $first === '' || $last === '' || $phone === '') { header('Location: ' . $page . '?error=1#register'); exit; }
$name = "$first $last";
$now  = date('Y-m-d H:i');

// ---------- Notion ----------
$status = 'Registered'; $notionNote = 'Notion: not set up (notion-config.php not found).';
if ($token) {
  $n = registered_count($token);
  if ($n !== null && $n >= MAX_PLACES) { $status = 'Waiting list'; }
  $txt = function($v) { $v = (string)$v; return ['rich_text' => $v === '' ? [] : [['text' => ['content' => mb_substr($v, 0, 2000)]]]]; };

  $leadId = null;
  [$c, $r] = notion($token, 'POST', 'databases/' . LEADS_DB . '/query', ['filter' => ['property' => 'Email', 'email' => ['equals' => $email]], 'page_size' => 1]);
  if ($c === 200 && !empty($r['results'][0]['id'])) {
    $leadId = $r['results'][0]['id'];
    notion($token, 'PATCH', "pages/$leadId", ['properties' => ['Last Contact' => ['date' => ['start' => date('Y-m-d')]]]]);
  } else {
    [$c2, $r2] = notion($token, 'POST', 'pages', ['parent' => ['database_id' => LEADS_DB], 'properties' => [
      'Name' => ['title' => [['text' => ['content' => $name]]]],
      'Email' => ['email' => $email],
      'Phone' => ['phone_number' => $phone],
      'Last Contact' => ['date' => ['start' => date('Y-m-d')]],
      'Consent newsletter' => ['select' => ['name' => 'Yes']],
      'Notes' => $txt('Registered for the DYWS Hike on 20 Dec 2026 via the website (' . $now . ').'),
    ]]);
    if ($c2 === 200) { $leadId = $r2['id'] ?? null; }
  }
  $props = [
    'Name' => ['title' => [['text' => ['content' => $name]]]],
    'Event' => ['select' => ['name' => EVENT_NAME]],
    'Status' => ['select' => ['name' => $status]],
    'Registered on' => ['date' => ['start' => date('c')]],
    'Email' => ['email' => $email],
    'Phone' => ['phone_number' => $phone],
    'Language' => ['select' => ['name' => $nl ? 'NL' : 'EN']],
    'Intention' => $txt($intention),
    'Newsletter' => ['checkbox' => true],
    'Interested in Botswana trail' => ['checkbox' => $curious],
  ];
  if ($leadId) { $props['Participant'] = ['relation' => [['id' => $leadId]]]; }
  [$c3, $r3] = notion($token, 'POST', 'pages', ['parent' => ['database_id' => HIKE_DB], 'properties' => $props]);
  $notionNote = $c3 === 200
    ? 'Notion: saved to Hike Registrations' . (!empty($r3['url']) ? ' — ' . $r3['url'] : '') . ($leadId ? '' : ' (could not link to Leads / Participants)')
    : 'Notion: NOT saved (error ' . $c3 . ': ' . ($r3['message'] ?? 'no response') . '). Please add this registration by hand.';
  if ($n === null) { $notionNote .= ' (Could not count registrations; please check the 15-place limit yourself.)'; }
}

// ---------- Sender newsletter (registering includes the newsletter, as stated on the form) ----------
$senderNote = 'Newsletter: not added (sender-config.php not found). Please add by hand.';
$scfg = cfg('sender-config.php');
if (is_array($scfg) && !empty($scfg['api_token'])) {
  $group = ($nl && !empty($scfg['group_nl'])) ? $scfg['group_nl'] : ($scfg['group_en'] ?? '');
  $payload = ['email' => $email, 'firstname' => $first, 'lastname' => $last, 'trigger_automation' => true];
  if ($group !== '') { $payload['groups'] = [$group]; }
  $ch = curl_init('https://api.sender.net/v2/subscribers');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $scfg['api_token'], 'Content-Type: application/json', 'Accept: application/json'],
    CURLOPT_POSTFIELDS => json_encode($payload)]);
  $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $json = json_decode((string)$res, true);
  $senderNote = ($code >= 200 && $code < 300 && !empty($json['success'])) ? 'Newsletter: added to Sender.' : 'Newsletter: NOT added to Sender (HTTP ' . $code . '). Please add by hand.';
}

// ---------- e-mails ----------
$wait = $status === 'Waiting list';
$from = "From: Discover Your Wild Self <website@discoveryourwildself.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
$summary = "Name: $name\nEmail: $email\nMobile: $phone\nLanguage: " . ($nl ? 'Dutch' : 'English')
         . "\nCurious about the Botswana trail: " . ($curious ? 'yes' : 'no')
         . "\nIntention:\n" . ($intention !== '' ? $intention : '-') . "\n\nRegistered: $now\n";
$toRick = @mail(RICK, '=?UTF-8?B?' . base64_encode(($wait ? 'WAITING LIST – ' : '') . "Hike 20 Dec: $name") . '?=',
  "New registration for the Discover Your Wild Self Hike on Sunday 20 December.\nStatus: $status\n$notionNote\n$senderNote\n\n$summary",
  $from . "Reply-To: $email\r\n");

if ($nl) {
  $subj = $wait ? 'Je staat op de wachtlijst – Discover Your Wild Self Hike, 20 december' : 'Je bent aangemeld – Discover Your Wild Self Hike, 20 december';
  $body = "Hoi $first,\n\n"
    . ($wait ? "Dank je voor je aanmelding! De wandeling zit op dit moment vol (15 plekken), dus je staat op de wachtlijst. Komt er een plek vrij, dan laat ik het je meteen weten.\n\n"
             : "Wat fijn dat je meegaat! Je plek voor de Discover Your Wild Self Hike is bevestigd.\n\n")
    . "Wanneer: zondag 20 december, 9.30–12.30 uur (kom graag 15 minuten eerder, dan kunnen we op tijd vertrekken)\n"
    . "Waar: Bezoekerscentrum De Kennemerduinen, Zeeweg 12, 2051 EC Overveen\n"
    . "Kosten: gratis\n\n"
    . "Neem mee: stevige wandelschoenen, warme en waterdichte kleding, water, iets te eten, eventueel een notitieboekje en pen, en iets om op te zitten.\n\n"
    . "De wandeling gaat bij (bijna) elk weer door. Kun je toch niet? Laat het me even weten door op deze e-mail te antwoorden, dan geef ik je plek aan iemand op de wachtlijst.\n\n"
    . "Je ontvangt voortaan ook de nieuwsbrief van Discover Your Wild Self. Afmelden kan altijd, via de link onderaan elke nieuwsbrief.\n\n"
    . "Tot dan!\nRick de Gaay Fortman\nDiscover Your Wild Self · discoveryourwildself.com/nl/\n+31 6 5883 7096\n";
} else {
  $subj = $wait ? "You're on the waiting list – Discover Your Wild Self Hike, 20 December" : "You're registered – Discover Your Wild Self Hike, 20 December";
  $body = "Hi $first,\n\n"
    . ($wait ? "Thank you for registering! The hike is currently full (15 places), so you're on the waiting list. If a place opens up, I'll let you know straight away.\n\n"
             : "So glad you're joining! Your place on the Discover Your Wild Self Hike is confirmed.\n\n")
    . "When: Sunday 20 December, 9:30–12:30 (please arrive 15 minutes early so we can leave on time)\n"
    . "Where: Bezoekerscentrum De Kennemerduinen, Zeeweg 12, 2051 EC Overveen\n"
    . "Cost: free\n\n"
    . "Bring: sturdy walking shoes, warm and waterproof clothing, water, a snack, optionally a journal and pen, and something to sit on.\n\n"
    . "The hike goes ahead in (almost) any weather. Can't make it after all? Just reply to this e-mail and I'll give your place to someone on the waiting list.\n\n"
    . "You'll also receive the Discover Your Wild Self newsletter from now on. You can unsubscribe at any time via the link at the bottom of every newsletter.\n\n"
    . "See you there!\nRick de Gaay Fortman\nDiscover Your Wild Self · discoveryourwildself.com\n+31 6 5883 7096\n";
}
@mail($email, '=?UTF-8?B?' . base64_encode($subj) . '?=', $body, $from . 'Reply-To: ' . RICK . "\r\n");

if (!$toRick && strpos($notionNote, 'saved') === false) { header('Location: ' . $page . '?error=1#register'); exit; }
header('Location: ' . $page . '?registered=' . ($wait ? 'wait' : '1') . '#register');
exit;
