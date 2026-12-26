package com.my.abcallmulti;

import android.Manifest;
import android.app.AlertDialog;
import android.app.role.RoleManager;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.Context;
import android.content.DialogInterface;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.BatteryManager;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.telecom.TelecomManager;
import android.text.InputType;
import android.view.View;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.Toast;

import androidx.appcompat.app.AppCompatActivity;
import androidx.core.content.ContextCompat;

import com.my.abcallmulti.databinding.MainBinding;

import java.util.ArrayList;
import java.util.List;
import java.util.regex.Pattern;

public class MainActivity extends AppCompatActivity {
    private static final int REQ_PERMS = 201;
    private static final int REQ_DEFAULT_DIALER = 202;
    private static final Pattern TOKEN_PATTERN = Pattern.compile("^[a-fA-F0-9]{64}$");

    private MainBinding binding;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private final Runnable tick = new Runnable() {
        @Override
        public void run() {
            updateUi();
            ui.postDelayed(this, 1500);
        }
    };

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        binding = MainBinding.inflate(getLayoutInflater());
        setContentView(binding.getRoot());
        setSupportActionBar(binding.toolbar);
        binding.btnConfigure.setOnClickListener(v -> showConfigDialog());
        binding.btnDefaultDialer.setOnClickListener(v -> requestDefaultDialer());
        binding.btnMergeCalls.setOnClickListener(v -> {
            boolean ok = ABCallInCallService.mergeConference();
            Toast.makeText(this, ok ? "Merging calls into conference…" : "Need 2 active/holding calls to merge.", Toast.LENGTH_SHORT).show();
        });
        binding.btnToggleService.setOnClickListener(v -> toggleService());
        binding.btnEndCall.setOnClickListener(v -> {
            Intent i = new Intent(this, CallService.class);
            i.setAction(CallService.ACTION_HANGUP);
            startService(i);
        });
        binding.deviceIdRow.setOnClickListener(v -> copyDeviceId());
        updateUi();
    }

    @Override
    protected void onResume() {
        super.onResume();
        updateUi();
        ui.removeCallbacks(tick);
        ui.postDelayed(tick, 1500);
    }

    @Override
    protected void onPause() {
        ui.removeCallbacks(tick);
        super.onPause();
    }

    private boolean isDefaultDialer() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            RoleManager rm = (RoleManager) getSystemService(ROLE_SERVICE);
            return rm != null && rm.isRoleHeld(RoleManager.ROLE_DIALER);
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            TelecomManager tm = (TelecomManager) getSystemService(TELECOM_SERVICE);
            return tm != null && getPackageName().equals(tm.getDefaultDialerPackage());
        }
        return false;
    }

    private void requestDefaultDialer() {
        try {
            if (isDefaultDialer()) {
                Toast.makeText(this, "ABCall Multi is already the Default Phone App.", Toast.LENGTH_SHORT).show();
                return;
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                RoleManager rm = (RoleManager) getSystemService(ROLE_SERVICE);
                if (rm != null && rm.isRoleAvailable(RoleManager.ROLE_DIALER)) {
                    startActivityForResult(rm.createRequestRoleIntent(RoleManager.ROLE_DIALER), REQ_DEFAULT_DIALER);
                    return;
                }
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                Intent i = new Intent(TelecomManager.ACTION_CHANGE_DEFAULT_DIALER);
                i.putExtra(TelecomManager.EXTRA_CHANGE_DEFAULT_DIALER_PACKAGE_NAME, getPackageName());
                startActivityForResult(i, REQ_DEFAULT_DIALER);
            }
        } catch (Exception e) {
            Toast.makeText(this, "Could not open Default Phone selector.", Toast.LENGTH_SHORT).show();
        }
    }

    private void copyDeviceId() {
        ClipboardManager cm = (ClipboardManager) getSystemService(Context.CLIPBOARD_SERVICE);
        if (cm != null) {
            cm.setPrimaryClip(ClipData.newPlainText("Device ID", CallService.getDeviceId(this)));
            Toast.makeText(this, "Device ID copied.", Toast.LENGTH_SHORT).show();
        }
    }

    private void showConfigDialog() {
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        int pad = (int) (20 * getResources().getDisplayMetrics().density);
        box.setPadding(pad, pad / 2, pad, 0);

        EditText url = new EditText(this);
        url.setSingleLine(true);
        url.setHint("https://your-domain.example/abcall/");
        url.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI);
        url.setText(CallService.getSavedServer(this));

        EditText token = new EditText(this);
        token.setSingleLine(true);
        token.setHint("64-char device token");
        token.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_PASSWORD);
        token.setText(CallService.getSavedToken(this));

        box.addView(url);
        box.addView(token);
        AlertDialog dialog = new AlertDialog.Builder(this)
                .setTitle("Configure Calling Server")
                .setMessage("Enter your HTTPS ABCall Multi URL and the 64-character device token.")
                .setView(box)
                .setPositiveButton("Save", null)
                .setNegativeButton("Cancel", null)
                .create();
        dialog.setOnShowListener(d -> dialog.getButton(DialogInterface.BUTTON_POSITIVE).setOnClickListener(v -> {
            String s = url.getText().toString().trim();
            String t = token.getText().toString().trim();
            Uri uri = Uri.parse(s);
            if (!"https".equalsIgnoreCase(uri.getScheme()) || uri.getHost() == null) {
                url.setError("Enter a valid HTTPS URL.");
                return;
            }
            if (!TOKEN_PATTERN.matcher(t).matches()) {
                token.setError("Enter the 64-char hex device token.");
                return;
            }
            CallService.saveServer(this, s, t);
            updateUi();
            Toast.makeText(this, "Saved.", Toast.LENGTH_SHORT).show();
            dialog.dismiss();
        }));
        dialog.show();
    }

    private void toggleService() {
        if (CallService.isEnabled(this)) {
            stopService(new Intent(this, CallService.class));
            CallService.setEnabled(this, false);
            updateUi();
            return;
        }
        if (CallService.getSavedServer(this).isEmpty() || CallService.getSavedToken(this).isEmpty()) {
            showConfigDialog();
            return;
        }
        new AlertDialog.Builder(this)
                .setTitle("Enable live call service?")
                .setMessage("While enabled, this phone can place and end SIM calls commanded by your server.")
                .setNegativeButton("Cancel", null)
                .setPositiveButton("Enable", (d, w) -> requestPerms())
                .show();
    }

    private void requestPerms() {
        List<String> list = new ArrayList<>();
        String[] need = {
                Manifest.permission.CALL_PHONE,
                Manifest.permission.READ_PHONE_STATE,
                Manifest.permission.ANSWER_PHONE_CALLS,
                Manifest.permission.RECORD_AUDIO
        };
        for (String p : need) {
            if (checkSelfPermission(p) != PackageManager.PERMISSION_GRANTED) list.add(p);
        }
        if (Build.VERSION.SDK_INT >= 33 && checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
            list.add(Manifest.permission.POST_NOTIFICATIONS);
        }
        if (!list.isEmpty()) requestPermissions(list.toArray(new String[0]), REQ_PERMS);
        else startCallService();
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode != REQ_PERMS) return;
        if (checkSelfPermission(Manifest.permission.CALL_PHONE) == PackageManager.PERMISSION_GRANTED) {
            startCallService();
        } else {
            Toast.makeText(this, "CALL_PHONE permission is required.", Toast.LENGTH_LONG).show();
        }
    }

    private void startCallService() {
        CallService.setEnabled(this, true);
        Intent svc = new Intent(this, CallService.class);
        if (Build.VERSION.SDK_INT >= 26) startForegroundService(svc);
        else startService(svc);
        updateUi();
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

    private void updateUi() {
        if (binding == null) return;
        boolean enabled = CallService.isEnabled(this);
        String callState = CallService.getActiveCallState(this);
        String callPhone = CallService.getActiveCallPhone(this);
        boolean onCall = enabled && !"idle".equals(callState);

        if (onCall) {
            binding.statusPill.setText(callState.toUpperCase());
            binding.statusPill.setBackgroundResource(R.drawable.bg_pill_calling);
            binding.statusPill.setTextColor(ContextCompat.getColor(this, R.color.accent_amber));
        } else if (enabled) {
            binding.statusPill.setText("ONLINE");
            binding.statusPill.setBackgroundResource(R.drawable.bg_pill_online);
            binding.statusPill.setTextColor(ContextCompat.getColor(this, R.color.accent_green));
        } else {
            binding.statusPill.setText("STOPPED");
            binding.statusPill.setBackgroundResource(R.drawable.bg_pill_stopped);
            binding.statusPill.setTextColor(ContextCompat.getColor(this, R.color.text_secondary));
        }

        binding.statusText.setText(CallService.getLastStatus(this));
        binding.activeCallText.setText(onCall ? ("Live: " + callPhone) : "No active call");
        binding.btnEndCall.setVisibility(onCall ? View.VISIBLE : View.GONE);
        binding.btnMergeCalls.setVisibility(ABCallInCallService.getCallCount() >= 2 ? View.VISIBLE : View.GONE);
        binding.btnToggleService.setText(enabled ? "Stop Live Call Service" : "Start Live Call Service");
        binding.btnToggleService.setBackgroundResource(enabled ? R.drawable.bg_btn_stop : R.drawable.bg_btn_start);
        binding.completedCountText.setText(String.valueOf(CallService.getCompletedCount(this)));
        binding.failedCountText.setText(String.valueOf(CallService.getFailedCount(this)));
        int bat = readBattery();
        binding.batteryText.setText(bat >= 0 ? bat + "%" : "--%");

        String srv = CallService.getSavedServer(this);
        binding.serverText.setText(srv.isEmpty() ? "Not configured" : (Uri.parse(srv).getHost() != null ? Uri.parse(srv).getHost() : srv));
        String id = CallService.getDeviceId(this);
        binding.deviceIdText.setText(id.length() > 14 ? id.substring(0, 14) + "…" : id);

        boolean def = isDefaultDialer();
        binding.btnDefaultDialer.setText(def ? "✓ Default Phone App Enabled" : "Set as Default Phone App");
        binding.btnDefaultDialer.setTextColor(ContextCompat.getColor(this, def ? R.color.accent_green : R.color.accent_blue));
    }
}
