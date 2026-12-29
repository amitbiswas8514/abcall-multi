<?php
declare(strict_types=1);

/**
 * Gemini Live API (v1beta Live Interactions + WebRTC) Bridge
 *
 * Keeps GEMINI_API_KEY strictly on the server while allowing the browser dashboard
 * to talk over a live call via native WebRTC (PC mic -> Gemini -> PC speaker/cable).
 *
 * Admin endpoints (session cookie + CSRF):
 *   GET  gemini_live.php?action=config       Get saved Gemini Live config (no raw API key)
 *   POST gemini_live.php?action=save_config  Save API key, voice, language, persona
 *   POST gemini_live.php?action=start        Create a live gemini-live-1 interaction
 *   POST gemini_live.php?action=webrtc       Exchange WebRTC offer_sdp for answer_sdp
 */

require_once __DIR__.'/common.php';
call_require_admin();

$action = strtolower(trim((string) ($_GET['action'] ?? 'config')));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function gemini_api_key(): string
{
    $env = trim((string) getenv('GEMINI_API_KEY'));
    if ($env !== '') {
        return $env;
    }

    return trim((string) (call_get_setting('gemini_api_key', '') ?? ''));
}

function gemini_http_json(string $url, string $apiKey, array $payload): array
{
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return ['ok' => false, 'status' => 500, 'error' => 'Failed to encode request.'];
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: '.$apiKey,
            ],
            CURLOPT_POSTFIELDS => $json,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            return ['ok' => false, 'status' => 502, 'error' => 'Network error: '.$err];
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nx-goog-api-key: {$apiKey}\r\n",
                'content' => $json,
                'timeout' => 20,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $hdr) {
            if (preg_match('/^HTTP\/\S+\s+(\d+)/i', $hdr, $m)) {
                $status = (int) $m[1];
                break;
            }
        }
        if ($body === false) {
            return ['ok' => false, 'status' => 502, 'error' => 'Failed to reach Gemini API.'];
        }
    }

    $decoded = json_decode((string) $body, true);
    if ($status >= 200 && $status < 300 && is_array($decoded)) {
        return ['ok' => true, 'status' => $status, 'data' => $decoded];
    }

    $msg = '';
    if (is_array($decoded)) {
        if (isset($decoded['error']['message'])) {
            $msg = (string) $decoded['error']['message'];
        } elseif (isset($decoded[0]['error']['message'])) {
            $msg = (string) $decoded[0]['error']['message'];
        } elseif (isset($decoded['message'])) {
            $msg = (string) $decoded['message'];
        }
    }
    if ($msg === '') {
        $rawSnippet = trim(preg_replace('/\s+/', ' ', substr((string) $body, 0, 260)) ?? '');
        $msg = $rawSnippet !== '' ? "Gemini API HTTP {$status}: {$rawSnippet}" : "Gemini API HTTP {$status}";
    }

    return ['ok' => false, 'status' => $status ?: 502, 'error' => $msg];
}

if ($action === 'config' && $method === 'GET') {
    $key = gemini_api_key();
    call_json([
        'ok' => true,
        'has_key' => $key !== '',
        'key_source' => getenv('GEMINI_API_KEY') ? 'env' : ($key !== '' ? 'settings' : 'none'),
        'model' => 'gemini-live-1',
        'voice' => (string) (call_get_setting('gemini_voice', 'Fola') ?? 'Fola'),
        'language' => (string) (call_get_setting('gemini_language', 'en-US') ?? 'en-US'),
        'system_instruction' => (string) (call_get_setting(
            'gemini_system_instruction',
            'You are a friendly, concise voice assistant answering a live phone call. Keep replies short and natural.'
        ) ?? ''),
    ]);
}

if ($action === 'save_config' && $method === 'POST') {
    $input = call_read_json() ?: $_POST;
    $csrf = (string) ($input['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($csrf === '' || ! hash_equals(call_csrf_token(), $csrf)) {
        call_json(['ok' => false, 'error' => 'Invalid CSRF token.'], 419);
    }

    $apiKey = trim((string) ($input['api_key'] ?? ''));
    if ($apiKey !== '') {
        call_set_setting('gemini_api_key', $apiKey);
    }
    $voice = trim((string) ($input['voice'] ?? 'Fola'));
    $language = trim((string) ($input['language'] ?? 'en-US'));
    $persona = trim((string) ($input['system_instruction'] ?? ''));

    if ($voice !== '') {
        call_set_setting('gemini_voice', substr($voice, 0, 64));
    }
    if ($language !== '') {
        call_set_setting('gemini_language', substr($language, 0, 32));
    }
    call_set_setting('gemini_system_instruction', substr($persona, 0, 4000));

    call_log('info', 'gemini', 'Gemini Live config saved', [
        'voice' => $voice,
        'language' => $language,
        'key_updated' => $apiKey !== '',
    ]);
    call_json(['ok' => true, 'has_key' => gemini_api_key() !== '']);
}

if ($action === 'start' && $method === 'POST') {
    $input = call_read_json() ?: $_POST;
    $csrf = (string) ($input['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($csrf === '' || ! hash_equals(call_csrf_token(), $csrf)) {
        call_log('warn', 'gemini', 'Gemini start rejected: invalid CSRF token');
        call_json(['ok' => false, 'error' => 'Invalid CSRF token.'], 419);
    }

    $apiKey = gemini_api_key();
    if ($apiKey === '') {
        call_log('error', 'gemini', 'Gemini start failed: API key not configured');
        call_json(['ok' => false, 'error' => 'Save your Gemini API key in Gemini Live settings first.'], 400);
    }

    $voice = trim((string) ($input['voice'] ?? call_get_setting('gemini_voice', 'Fola') ?? 'Fola')) ?: 'Fola';
    $language = trim((string) ($input['language'] ?? call_get_setting('gemini_language', 'en-US') ?? 'en-US')) ?: 'en-US';
    $persona = trim((string) ($input['system_instruction'] ?? call_get_setting('gemini_system_instruction', '') ?? ''));

    $payload = [
        'model' => 'gemini-live-1',
        'store' => false,
        'generation_config' => [
            'thinking_level' => 'minimal',
            'speech_config' => [
                ['voice' => $voice, 'language' => $language],
            ],
        ],
    ];
    if ($persona !== '') {
        $payload['system_instruction'] = $persona;
    }

    $res = gemini_http_json('https://generativelanguage.googleapis.com/v1beta/interactions', $apiKey, $payload);
    if (! $res['ok']) {
        call_log('error', 'gemini', 'Gemini start failed: '.$res['error'], [
            'http_status' => $res['status'],
            'voice' => $voice,
            'language' => $language,
        ]);
        call_json(['ok' => false, 'error' => $res['error']], $res['status'] >= 400 ? $res['status'] : 502);
    }

    $id = (string) ($res['data']['id'] ?? '');
    if ($id === '') {
        call_log('error', 'gemini', 'Gemini start failed: API did not return interaction ID', ['http_status' => $res['status']]);
        call_json(['ok' => false, 'error' => 'Gemini API did not return an interaction ID.'], 502);
    }

    call_log('info', 'gemini', "Gemini Live interaction started ({$id})", ['voice' => $voice, 'language' => $language]);
    call_json(['ok' => true, 'interaction_id' => $id, 'model' => 'gemini-live-1']);
}

if ($action === 'webrtc' && $method === 'POST') {
    $input = call_read_json() ?: $_POST;
    $csrf = (string) ($input['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($csrf === '' || ! hash_equals(call_csrf_token(), $csrf)) {
        call_log('warn', 'gemini', 'Gemini WebRTC rejected: invalid CSRF token');
        call_json(['ok' => false, 'error' => 'Invalid CSRF token.'], 419);
    }

    $apiKey = gemini_api_key();
    if ($apiKey === '') {
        call_log('error', 'gemini', 'Gemini WebRTC failed: API key not configured');
        call_json(['ok' => false, 'error' => 'Gemini API key is not configured.'], 400);
    }

    $interactionId = trim((string) ($input['interaction_id'] ?? ''));
    $offerSdp = (string) ($input['offer_sdp'] ?? '');
    if (! preg_match('/^[A-Za-z0-9._-]+$/', $interactionId)) {
        call_log('error', 'gemini', 'Gemini WebRTC failed: invalid interaction_id');
        call_json(['ok' => false, 'error' => 'Invalid interaction_id.'], 400);
    }
    if (trim($offerSdp) === '') {
        call_log('error', 'gemini', 'Gemini WebRTC failed: missing offer_sdp', ['interaction_id' => $interactionId]);
        call_json(['ok' => false, 'error' => 'Missing offer_sdp.'], 400);
    }

    $url = 'https://generativelanguage.googleapis.com/v1beta/interactions/'.rawurlencode($interactionId).':webrtc';
    $res = gemini_http_json($url, $apiKey, ['offer_sdp' => $offerSdp]);
    if (! $res['ok']) {
        call_log('error', 'gemini', 'Gemini WebRTC SDP exchange failed: '.$res['error'], [
            'http_status' => $res['status'],
            'interaction_id' => $interactionId,
        ]);
        call_json(['ok' => false, 'error' => $res['error']], $res['status'] >= 400 ? $res['status'] : 502);
    }

    $answerSdp = (string) ($res['data']['answer_sdp'] ?? '');
    if ($answerSdp === '') {
        call_log('error', 'gemini', 'Gemini WebRTC failed: no answer_sdp returned', ['interaction_id' => $interactionId]);
        call_json(['ok' => false, 'error' => 'Gemini API did not return answer_sdp.'], 502);
    }

    call_log('info', 'gemini', "Gemini WebRTC SDP negotiated ({$interactionId})");
    call_json(['ok' => true, 'answer_sdp' => $answerSdp]);
}

call_json(['error' => 'Unknown action.'], 400);
