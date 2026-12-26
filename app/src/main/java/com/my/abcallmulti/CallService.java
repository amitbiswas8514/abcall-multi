package com.my.abcallmulti;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.media.AudioFormat;
import android.media.AudioManager;
import android.media.AudioRecord;
import android.media.MediaPlayer;
import android.media.MediaRecorder;
import android.net.ConnectivityManager;
import android.net.Network;
import android.net.NetworkCapabilities;
import android.net.Uri;
import android.os.BatteryManager;
import android.os.Build;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;
import android.telecom.TelecomManager;
import android.telephony.PhoneStateListener;
import android.telephony.TelephonyManager;

import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.util.UUID;
import java.util.concurrent.atomic.AtomicBoolean;

public class CallService extends Service {
    private static final String PREFS = "abcall_config";
    private static final String CHANNEL_ID = "abcall_gateway";
    private static final int NOTIFICATION_ID = 10;
    private static final int POLL_DELAY_MS = 2000;
    private static final int HEARTBEAT_MS = 10000;

    public static final String ACTION_HANGUP = "com.my.abcallmulti.HANGUP";

    private static CallService runningInstance;

    public static void onInCallStateChanged(String state) {
        CallService svc = runningInstance;
        if (svc == null || svc.currentCallId <= 0) return;
        if ("dialing".equals(state)) {
            svc.currentCallState = "dialing";
            svc.reportCallUpdate(svc.currentCallId, "dialing", 0, "");
            svc.recordStatus("Dialing " + svc.currentCallPhone);
        } else if ("ringing".equals(state)) {
            svc.currentCallState = "ringing";
            svc.reportCallUpdate(svc.currentCallId, "ringing", 0, "");
            svc.recordStatus("Ringing " + svc.currentCallPhone);
        } else if ("active".equals(state)) {
            if (!"active".equals(svc.currentCallState)) {
                svc.currentCallState = "active";
                svc.callActiveStartedAt = System.currentTimeMillis();
                svc.reportCallUpdate(svc.currentCallId, "active", 0, "");
                svc.recordStatus("Live call: " + svc.currentCallPhone);
                if (svc.pendingAudioFile != null && !svc.pendingAudioFile.isEmpty()) {
                    svc.playRemoteAudio(svc.pendingAudioFile);
                }
                if (svc.pendingStreamAudio) {
                    svc.startAudioStreaming(svc.currentCallId);
                }
            }
        } else if ("ended".equals(state)) {
            svc.finishActiveCall();
        }
    }

    private final AtomicBoolean pollInFlight = new AtomicBoolean(false);
    private Handler handler;
    private NotificationManager nm;
    private TelephonyManager telephonyManager;
    private boolean foregroundStarted;
    private long lastHeartbeat;
    private String deviceId;

    private int currentCallId = 0;
    private String currentCallPhone = "";
    private String currentCallState = "idle"; // idle | dialing | ringing | active
    private long callActiveStartedAt = 0;
    private String pendingAudioFile = "";
    private boolean pendingStreamAudio = false;
    private MediaPlayer mediaPlayer;
    private volatile boolean streamingActive = false;

    public static boolean isEnabled(Context ctx) {
        return ctx.getSharedPreferences(PREFS, MODE_PRIVATE).getBoolean("enabled", false);
    }

    public static void setEnabled(Context ctx, boolean enabled) {
        ctx.getSharedPreferences(PREFS, MODE_PRIVATE).edit().putBoolean("enabled", enabled).apply();
    }

    public static String getSavedServer(Context ctx) {
        String s = ctx.getSharedPreferences(PREFS, MODE_PRIVATE).getString("server_url", "");
        s = s == null ? "" : s.trim();
        return s.isEmpty() || s.endsWith("/") ? s : s + "/";
    }

    public static String getSavedToken(Context ctx) {
        String t = ctx.getSharedPreferences(PREFS, MODE_PRIVATE).getString("device_token", "");
        return t == null ? "" : t;
    }

    public static void saveServer(Context ctx, String server, String token) {
        String n = server.trim();
        if (!n.endsWith("/")) n += "/";
        ctx.getSharedPreferences(PREFS, MODE_PRIVATE).edit()
                .putString("server_url", n)
                .putString("device_token", token.trim().toLowerCase())
                .apply();
    }

    public static String getDeviceId(Context ctx) {
        SharedPreferences p = ctx.getSharedPreferences(PREFS, MODE_PRIVATE);
        String id = p.getString("device_id", "");
        if (id == null || id.isEmpty()) {
            id = UUID.randomUUID().toString().replace("-", "");
            p.edit().putString("device_id", id).apply();
        }
        return id;
    }

    public static String getLastStatus(Context ctx) {
        return ctx.getSharedPreferences(PREFS, MODE_PRIVATE).getString("last_status", "Idle");
    }

    public static String getActiveCallState(Context ctx) {
        return ctx.getSharedPreferences(PREFS, MODE_PRIVATE).getString("call_state", "idle");
    }

    public static String getActiveCallPhone(Context ctx) {
        return ctx.getSharedPreferences(PREFS, MODE_PRIVATE).getString("call_phone", "");
    }

    public static int getCompletedCount(Context ctx) {
        return ctx.getSharedPreferences(PREFS, MODE_PRIVATE).getInt("stat_completed", 0);
    }

    public static int getFailedCount(Context ctx) {
        return ctx.getSharedPreferences(PREFS, MODE_PRIVATE).getInt("stat_failed", 0);
    }

    private void recordStatus(String status) {
        getSharedPreferences(PREFS, MODE_PRIVATE).edit()
                .putString("last_status", status)
                .putString("call_state", currentCallState)
                .putString("call_phone", currentCallPhone)
                .apply();
        handler.post(() -> ensureForeground(status));
    }

    private void incStat(String key) {
        SharedPreferences p = getSharedPreferences(PREFS, MODE_PRIVATE);
        p.edit().putInt(key, p.getInt(key, 0) + 1).apply();
    }

    private final PhoneStateListener phoneListener = new PhoneStateListener() {
        @Override
        public void onCallStateChanged(int state, String phoneNumber) {
            if (currentCallId <= 0) return;
            if (state == TelephonyManager.CALL_STATE_RINGING) {
                currentCallState = "ringing";
                reportCallUpdate(currentCallId, "ringing", 0, "");
                recordStatus("Ringing " + currentCallPhone);
            } else if (state == TelephonyManager.CALL_STATE_OFFHOOK) {
                if (!"active".equals(currentCallState)) {
                    currentCallState = "active";
                    callActiveStartedAt = System.currentTimeMillis();
                    reportCallUpdate(currentCallId, "active", 0, "");
                    recordStatus("Live call: " + currentCallPhone);
                }
            } else if (state == TelephonyManager.CALL_STATE_IDLE) {
                if ("dialing".equals(currentCallState) || "ringing".equals(currentCallState) || "active".equals(currentCallState)) {
                    int dur = callActiveStartedAt > 0
                            ? (int) Math.max(0, (System.currentTimeMillis() - callActiveStartedAt) / 1000L)
                            : 0;
                    int finishedId = currentCallId;
                    currentCallId = 0;
                    currentCallPhone = "";
                    currentCallState = "idle";
                    callActiveStartedAt = 0;
                    incStat("stat_completed");
                    reportCallUpdate(finishedId, "ended", dur, "");
                    recordStatus("Online · Call ended (" + dur + "s)");
                }
            }
        }
    };

    @Override
    public void onCreate() {
        super.onCreate();
        runningInstance = this;
        handler = new Handler(Looper.getMainLooper());
        nm = (NotificationManager) getSystemService(NOTIFICATION_SERVICE);
        telephonyManager = (TelephonyManager) getSystemService(TELEPHONY_SERVICE);
        deviceId = getDeviceId(this);
        ensureForeground("Connecting to ABCall server…");
        try {
            if (telephonyManager != null && checkSelfPermission(android.Manifest.permission.READ_PHONE_STATE) == PackageManager.PERMISSION_GRANTED) {
                telephonyManager.listen(phoneListener, PhoneStateListener.LISTEN_CALL_STATE);
            }
        } catch (Exception ignored) {
        }
        scheduleLoop(1000);
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        ensureForeground("ABCall Multi active");
        if (intent != null && ACTION_HANGUP.equals(intent.getAction())) {
            endCurrentCall();
            return START_NOT_STICKY;
        }
        if (!isEnabled(this) || getSavedServer(this).isEmpty() || getSavedToken(this).isEmpty()) {
            stopSelf();
            return START_NOT_STICKY;
        }
        return START_NOT_STICKY;
    }

    @Override
    public void onDestroy() {
        if (runningInstance == this) runningInstance = null;
        if (handler != null) handler.removeCallbacksAndMessages(null);
        try {
            if (telephonyManager != null) {
                telephonyManager.listen(phoneListener, PhoneStateListener.LISTEN_NONE);
            }
        } catch (Exception ignored) {
        }
        currentCallState = "idle";
        currentCallPhone = "";
        recordStatus("Stopped");
        if (nm != null) nm.cancel(NOTIFICATION_ID);
        if (Build.VERSION.SDK_INT >= 24) stopForeground(STOP_FOREGROUND_REMOVE);
        else stopForeground(true);
        super.onDestroy();
    }

    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }

    private void scheduleLoop(long delayMs) {
        handler.postDelayed(() -> {
            if (!isEnabled(CallService.this)) {
                stopSelf();
                return;
            }
            if (!isOnline()) {
                recordStatus("No internet connection");
            } else {
                long now = System.currentTimeMillis();
                if (now - lastHeartbeat >= HEARTBEAT_MS) {
                    sendHeartbeat();
                    lastHeartbeat = now;
                }
                pollServer();
            }
            if (isEnabled(CallService.this)) {
                scheduleLoop(POLL_DELAY_MS);
            }
        }, delayMs);
    }

    private HttpURLConnection openConnection(String path) throws Exception {
        String base = getSavedServer(this);
        if (!base.startsWith("https://")) throw new IllegalStateException("HTTPS required");
        HttpURLConnection c = (HttpURLConnection) new URL(base + path).openConnection();
        c.setConnectTimeout(6000);
        c.setReadTimeout(8000);
        c.setUseCaches(false);
        c.setRequestProperty("Accept", "application/json");
        c.setRequestProperty("Authorization", "Bearer " + getSavedToken(this));
        c.setRequestProperty("X-Device-ID", deviceId);
        return c;
    }

    private int readBattery() {
        try {
            BatteryManager bm = (BatteryManager) getSystemService(BATTERY_SERVICE);
            if (bm != null) {
                int l = bm.getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY);
                if (l >= 0 && l <= 100) return l;
            }
        } catch (Exception ignored) {
        }
        return -1;
    }

    private void sendHeartbeat() {
        new Thread(() -> {
            HttpURLConnection c = null;
            try {
                c = openConnection("device.php");
                c.setRequestMethod("POST");
                c.setDoOutput(true);
                c.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8");
                String body = "action=ping&app_version=1.0&call_state=" + URLEncoder.encode(currentCallState, "UTF-8")
                        + "&call_phone=" + URLEncoder.encode(currentCallPhone, "UTF-8");
                int bat = readBattery();
                if (bat >= 0) body += "&battery=" + bat;
                try (OutputStream os = c.getOutputStream()) {
                    os.write(body.getBytes(StandardCharsets.UTF_8));
                }
                c.getResponseCode();
            } catch (Exception ignored) {
            } finally {
                if (c != null) c.disconnect();
            }
        }, "abcall-hb").start();
    }

    private void pollServer() {
        if (!pollInFlight.compareAndSet(false, true)) return;
        new Thread(() -> {
            HttpURLConnection c = null;
            try {
                c = openConnection("call.php?action=poll");
                int code = c.getResponseCode();
                if (code != 200) {
                    recordStatus("Auth failed (HTTP " + code + ")");
                    return;
                }
                JSONObject res = new JSONObject(readBody(c.getInputStream()));
                String cmd = res.optString("command", "none");
                if ("hangup".equals(cmd)) {
                    endCurrentCall();
                } else if (("call".equals(cmd) || "conference_call".equals(cmd)) && res.has("call") && !res.isNull("call")) {
                    JSONObject call = res.getJSONObject("call");
                    int id = call.getInt("id");
                    String phone = call.getString("phone");
                    boolean speaker = call.optBoolean("speaker", false) || "conference_call".equals(cmd);
                    String audioFile = call.isNull("audio_file") ? "" : call.optString("audio_file", "");
                    boolean streamAudio = call.optBoolean("stream_audio", false);
                    placeCall(id, phone, speaker, audioFile, streamAudio);
                } else if ("idle".equals(currentCallState)) {
                    recordStatus("Online · Waiting for calls");
                }
            } catch (Exception ignored) {
                recordStatus("Server unavailable");
            } finally {
                if (c != null) c.disconnect();
                pollInFlight.set(false);
            }
        }, "abcall-poll").start();
    }

    private void stopAudioFeatures() {
        streamingActive = false;
        try {
            if (mediaPlayer != null) {
                mediaPlayer.stop();
                mediaPlayer.release();
                mediaPlayer = null;
            }
        } catch (Exception ignored) {
        }
    }

    private void playRemoteAudio(String filename) {
        new Thread(() -> {
            HttpURLConnection c = null;
            try {
                c = openConnection("audio.php?action=download&file=" + URLEncoder.encode(filename, "UTF-8"));
                if (c.getResponseCode() != 200) return;
                File out = new File(getCacheDir(), "playback_" + filename);
                try (InputStream is = c.getInputStream(); FileOutputStream fos = new FileOutputStream(out)) {
                    byte[] buf = new byte[8192];
                    int n;
                    while ((n = is.read(buf)) != -1) fos.write(buf, 0, n);
                }
                AudioManager am = (AudioManager) getSystemService(AUDIO_SERVICE);
                if (am != null) {
                    am.setSpeakerphoneOn(true);
                    int max = am.getStreamMaxVolume(AudioManager.STREAM_MUSIC);
                    am.setStreamVolume(AudioManager.STREAM_MUSIC, max, 0);
                }
                ABCallInCallService.setSpeaker(true);
                handler.post(() -> {
                    try {
                        if (mediaPlayer != null) mediaPlayer.release();
                        mediaPlayer = new MediaPlayer();
                        mediaPlayer.setDataSource(out.getAbsolutePath());
                        mediaPlayer.setOnCompletionListener(mp -> stopAudioFeatures());
                        mediaPlayer.prepare();
                        mediaPlayer.start();
                    } catch (Exception ignored) {
                    }
                });
            } catch (Exception ignored) {
            } finally {
                if (c != null) c.disconnect();
            }
        }, "abcall-play").start();
    }

    private void startAudioStreaming(int callId) {
        if (streamingActive) return;
        if (checkSelfPermission(android.Manifest.permission.RECORD_AUDIO) != PackageManager.PERMISSION_GRANTED) return;
        streamingActive = true;
        new Thread(() -> {
            final int sampleRate = 8000;
            final int minBuf = AudioRecord.getMinBufferSize(
                    sampleRate, AudioFormat.CHANNEL_IN_MONO, AudioFormat.ENCODING_PCM_16BIT);
            if (minBuf <= 0) { streamingActive = false; return; }
            AudioRecord recorder = null;
            try {
                recorder = new AudioRecord(
                        MediaRecorder.AudioSource.MIC,
                        sampleRate,
                        AudioFormat.CHANNEL_IN_MONO,
                        AudioFormat.ENCODING_PCM_16BIT,
                        Math.max(minBuf, sampleRate * 2));
                if (recorder.getState() != AudioRecord.STATE_INITIALIZED) return;
                recorder.startRecording();
                byte[] chunk = new byte[sampleRate * 4]; // ~2s of 8kHz 16-bit mono PCM
                while (streamingActive && currentCallId == callId) {
                    int total = 0;
                    while (total < chunk.length && streamingActive && currentCallId == callId) {
                        int read = recorder.read(chunk, total, chunk.length - total);
                        if (read <= 0) break;
                        total += read;
                    }
                    if (total > 0) {
                        byte[] wav = wrapWav(chunk, total, sampleRate, 1, 16);
                        uploadAudioChunk(callId, wav);
                    }
                }
            } catch (Exception ignored) {
            } finally {
                streamingActive = false;
                if (recorder != null) {
                    try { recorder.stop(); } catch (Exception ignored) {}
                    try { recorder.release(); } catch (Exception ignored) {}
                }
            }
        }, "abcall-stream").start();
    }

    private void uploadAudioChunk(int callId, byte[] wav) {
        HttpURLConnection c = null;
        try {
            c = openConnection("audio.php?action=upload_chunk&call_id=" + callId);
            c.setRequestMethod("POST");
            c.setDoOutput(true);
            c.setRequestProperty("Content-Type", "audio/wav");
            try (OutputStream os = c.getOutputStream()) {
                os.write(wav);
            }
            c.getResponseCode();
        } catch (Exception ignored) {
        } finally {
            if (c != null) c.disconnect();
        }
    }

    private static byte[] wrapWav(byte[] pcm, int pcmLen, int sampleRate, int channels, int bitsPerSample) {
        int byteRate = sampleRate * channels * bitsPerSample / 8;
        int totalDataLen = pcmLen + 36;
        ByteArrayOutputStream out = new ByteArrayOutputStream(pcmLen + 44);
        byte[] h = new byte[44];
        h[0] = 'R'; h[1] = 'I'; h[2] = 'F'; h[3] = 'F';
        h[4] = (byte) (totalDataLen & 0xff); h[5] = (byte) ((totalDataLen >> 8) & 0xff);
        h[6] = (byte) ((totalDataLen >> 16) & 0xff); h[7] = (byte) ((totalDataLen >> 24) & 0xff);
        h[8] = 'W'; h[9] = 'A'; h[10] = 'V'; h[11] = 'E';
        h[12] = 'f'; h[13] = 'm'; h[14] = 't'; h[15] = ' ';
        h[16] = 16; h[17] = 0; h[18] = 0; h[19] = 0;
        h[20] = 1; h[21] = 0;
        h[22] = (byte) channels; h[23] = 0;
        h[24] = (byte) (sampleRate & 0xff); h[25] = (byte) ((sampleRate >> 8) & 0xff);
        h[26] = (byte) ((sampleRate >> 16) & 0xff); h[27] = (byte) ((sampleRate >> 24) & 0xff);
        h[28] = (byte) (byteRate & 0xff); h[29] = (byte) ((byteRate >> 8) & 0xff);
        h[30] = (byte) ((byteRate >> 16) & 0xff); h[31] = (byte) ((byteRate >> 24) & 0xff);
        h[32] = (byte) (channels * bitsPerSample / 8); h[33] = 0;
        h[34] = (byte) bitsPerSample; h[35] = 0;
        h[36] = 'd'; h[37] = 'a'; h[38] = 't'; h[39] = 'a';
        h[40] = (byte) (pcmLen & 0xff); h[41] = (byte) ((pcmLen >> 8) & 0xff);
        h[42] = (byte) ((pcmLen >> 16) & 0xff); h[43] = (byte) ((pcmLen >> 24) & 0xff);
        out.write(h, 0, 44);
        out.write(pcm, 0, pcmLen);
        return out.toByteArray();
    }

    private void finishActiveCall() {
        stopAudioFeatures();
        if (currentCallId <= 0) return;
        int dur = callActiveStartedAt > 0
                ? (int) Math.max(0, (System.currentTimeMillis() - callActiveStartedAt) / 1000L)
                : 0;
        int finishedId = currentCallId;
        currentCallId = 0;
        currentCallPhone = "";
        currentCallState = "idle";
        callActiveStartedAt = 0;
        pendingAudioFile = "";
        pendingStreamAudio = false;
        incStat("stat_completed");
        reportCallUpdate(finishedId, "ended", dur, "");
        recordStatus("Online · Call ended (" + dur + "s)");
    }

    private void placeCall(int id, String phone, boolean speaker, String audioFile, boolean streamAudio) {
        if (checkSelfPermission(android.Manifest.permission.CALL_PHONE) != PackageManager.PERMISSION_GRANTED) {
            incStat("stat_failed");
            reportCallUpdate(id, "failed", 0, "CALL_PHONE permission missing");
            recordStatus("Missing CALL_PHONE permission");
            return;
        }
        try {
            currentCallId = id;
            currentCallPhone = phone;
            currentCallState = "dialing";
            callActiveStartedAt = 0;
            pendingAudioFile = audioFile == null ? "" : audioFile;
            pendingStreamAudio = streamAudio;
            ABCallInCallService.setPendingSpeaker(speaker);
            recordStatus("Dialing " + phone + "…");

            if (speaker) {
                AudioManager am = (AudioManager) getSystemService(AUDIO_SERVICE);
                if (am != null) am.setSpeakerphoneOn(true);
            }

            Uri telUri = Uri.parse("tel:" + phone);
            TelecomManager tm = (TelecomManager) getSystemService(TELECOM_SERVICE);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M && tm != null && getPackageName().equals(tm.getDefaultDialerPackage())) {
                android.os.Bundle extras = new android.os.Bundle();
                extras.putBoolean(TelecomManager.EXTRA_START_CALL_WITH_SPEAKERPHONE, speaker);
                tm.placeCall(telUri, extras);
            } else {
                Intent callIntent = new Intent(Intent.ACTION_CALL, telUri);
                callIntent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                startActivity(callIntent);
            }
            reportCallUpdate(id, "dialing", 0, "");
        } catch (Exception e) {
            incStat("stat_failed");
            currentCallId = 0;
            currentCallPhone = "";
            currentCallState = "idle";
            ABCallInCallService.setPendingSpeaker(false);
            reportCallUpdate(id, "failed", 0, e.getMessage() == null ? "Dial failed" : e.getMessage());
            recordStatus("Failed to dial " + phone);
        }
    }

    private void endCurrentCall() {
        boolean ended = ABCallInCallService.hangupActiveCall();
        if (!ended) {
            try {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P
                        && checkSelfPermission(android.Manifest.permission.ANSWER_PHONE_CALLS) == PackageManager.PERMISSION_GRANTED) {
                    TelecomManager tm = (TelecomManager) getSystemService(TELECOM_SERVICE);
                    if (tm != null) tm.endCall();
                }
            } catch (Exception ignored) {
            }
        }
        finishActiveCall();
    }

    private void reportCallUpdate(int id, String status, int durationSec, String error) {
        new Thread(() -> {
            HttpURLConnection c = null;
            try {
                c = openConnection("call.php");
                c.setRequestMethod("POST");
                c.setDoOutput(true);
                c.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8");
                String payload = "action=update&id=" + id
                        + "&status=" + URLEncoder.encode(status, "UTF-8")
                        + "&duration_sec=" + durationSec;
                if (error != null && !error.isEmpty()) {
                    payload += "&error=" + URLEncoder.encode(error, "UTF-8");
                }
                try (OutputStream os = c.getOutputStream()) {
                    os.write(payload.getBytes(StandardCharsets.UTF_8));
                }
                c.getResponseCode();
            } catch (Exception ignored) {
            } finally {
                if (c != null) c.disconnect();
            }
        }, "abcall-upd").start();
    }

    private String readBody(InputStream is) throws Exception {
        StringBuilder sb = new StringBuilder();
        try (BufferedReader br = new BufferedReader(new InputStreamReader(is, StandardCharsets.UTF_8))) {
            String line;
            while ((line = br.readLine()) != null) sb.append(line);
        }
        return sb.toString();
    }

    private boolean isOnline() {
        ConnectivityManager cm = (ConnectivityManager) getSystemService(CONNECTIVITY_SERVICE);
        if (cm == null) return false;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            Network n = cm.getActiveNetwork();
            if (n == null) return false;
            NetworkCapabilities caps = cm.getNetworkCapabilities(n);
            return caps != null && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET);
        }
        return true;
    }

    private Notification buildNotification(String text) {
        if (Build.VERSION.SDK_INT >= 26) {
            nm.createNotificationChannel(new NotificationChannel(CHANNEL_ID, "ABCall Multi", NotificationManager.IMPORTANCE_LOW));
        }
        Intent openIntent = new Intent(this, MainActivity.class);
        PendingIntent pi = PendingIntent.getActivity(this, 0, openIntent, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        Notification.Builder b = Build.VERSION.SDK_INT >= 26
                ? new Notification.Builder(this, CHANNEL_ID)
                : new Notification.Builder(this);
        return b.setContentTitle("ABCall Multi")
                .setContentText(text)
                .setContentIntent(pi)
                .setSmallIcon(android.R.drawable.sym_action_call)
                .setOnlyAlertOnce(true)
                .build();
    }

    private void ensureForeground(String text) {
        if (!foregroundStarted) {
            startForeground(NOTIFICATION_ID, buildNotification(text));
            foregroundStarted = true;
        } else {
            nm.notify(NOTIFICATION_ID, buildNotification(text));
        }
    }
}
