package com.my.abcallmulti;

import android.os.Build;
import android.telecom.Call;
import android.telecom.CallAudioState;
import android.telecom.InCallService;

import java.util.ArrayList;
import java.util.List;

public class ABCallInCallService extends InCallService {

    private static ABCallInCallService instance;
    private static final List<Call> activeCalls = new ArrayList<>();
    private static boolean pendingSpeaker;

    public static boolean isConnected() {
        return instance != null;
    }

    public static int getCallCount() {
        synchronized (activeCalls) {
            return activeCalls.size();
        }
    }

    public static void setPendingSpeaker(boolean speaker) {
        pendingSpeaker = speaker;
    }

    public static boolean mergeConference() {
        synchronized (activeCalls) {
            if (activeCalls.size() >= 2) {
                try {
                    activeCalls.get(0).conference(activeCalls.get(1));
                    return true;
                } catch (Exception ignored) {
                }
            }
        }
        return false;
    }

    public static boolean hangupActiveCall() {
        boolean any = false;
        synchronized (activeCalls) {
            for (Call call : new ArrayList<>(activeCalls)) {
                try {
                    call.disconnect();
                    any = true;
                } catch (Exception ignored) {
                }
            }
        }
        return any;
    }

    public static void setSpeaker(boolean on) {
        ABCallInCallService svc = instance;
        if (svc == null) return;
        try {
            svc.setAudioRoute(on ? CallAudioState.ROUTE_SPEAKER : CallAudioState.ROUTE_EARPIECE);
        } catch (Exception ignored) {
        }
    }

    private final Call.Callback callCallback = new Call.Callback() {
        @Override
        public void onStateChanged(Call call, int state) {
            dispatchState(state);
        }
    };

    private void dispatchState(int state) {
        if (state == Call.STATE_DIALING || state == Call.STATE_CONNECTING) {
            CallService.onInCallStateChanged("dialing");
        } else if (state == Call.STATE_RINGING) {
            CallService.onInCallStateChanged("ringing");
        } else if (state == Call.STATE_ACTIVE) {
            if (pendingSpeaker) {
                setSpeaker(true);
                pendingSpeaker = false;
            }
            CallService.onInCallStateChanged("active");
            // Auto-merge into conference when 2+ calls are present
            if (getCallCount() >= 2) {
                mergeConference();
            }
        } else if (state == Call.STATE_DISCONNECTED) {
            pendingSpeaker = false;
            if (getCallCount() <= 1) {
                CallService.onInCallStateChanged("ended");
            }
        }
    }

    @Override
    public void onCreate() {
        super.onCreate();
        instance = this;
    }

    @Override
    public void onDestroy() {
        if (instance == this) instance = null;
        super.onDestroy();
    }

    @Override
    public void onCallAdded(Call call) {
        super.onCallAdded(call);
        synchronized (activeCalls) {
            if (!activeCalls.contains(call)) activeCalls.add(call);
        }
        call.registerCallback(callCallback);
        int state = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S
                ? call.getDetails().getState()
                : call.getState();
        dispatchState(state);
    }

    @Override
    public void onCallRemoved(Call call) {
        super.onCallRemoved(call);
        try {
            call.unregisterCallback(callCallback);
        } catch (Exception ignored) {
        }
        boolean empty;
        synchronized (activeCalls) {
            activeCalls.remove(call);
            empty = activeCalls.isEmpty();
        }
        if (empty) {
            pendingSpeaker = false;
            CallService.onInCallStateChanged("ended");
        }
    }
}
