package com.ecom.orders;

import android.Manifest;
import android.content.Context;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.os.Build;
import android.provider.Settings;
import android.telephony.SubscriptionInfo;
import android.telephony.SubscriptionManager;

import androidx.core.app.ActivityCompat;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.net.HttpURLConnection;
import java.net.URL;
import java.util.List;
import java.util.UUID;

public class DeviceScanner {

    public interface DeviceDataCallback {
        void onReady(JSONObject data);
    }

    public static String getCleanBrand() {
        String brand = Build.BRAND;
        if (brand == null || brand.trim().isEmpty() || "generic".equalsIgnoreCase(brand) || "unknown".equalsIgnoreCase(brand)) {
            brand = Build.MANUFACTURER;
        }
        if (brand == null || brand.trim().isEmpty()) {
            return "";
        }
        brand = brand.trim();
        String[] parts = brand.split("\\s+");
        StringBuilder sb = new StringBuilder();
        for (String part : parts) {
            if (part.length() > 0) {
                sb.append(Character.toUpperCase(part.charAt(0)));
                if (part.length() > 1) {
                    sb.append(part.substring(1).toLowerCase());
                }
                sb.append(" ");
            }
        }
        return sb.toString().trim();
    }

    public static String getCleanModel() {
        return getCleanModel(getCleanBrand());
    }

    public static String getCleanModel(String brand) {
        String model = Build.MODEL;
        if (model == null || model.trim().isEmpty()) {
            model = Build.DEVICE;
        }
        if (model == null || model.trim().isEmpty()) {
            model = Build.PRODUCT;
        }
        if (model == null) return "";
        model = model.trim();
        if (brand != null && !brand.trim().isEmpty()) {
            String b = brand.trim();
            if (model.toLowerCase().startsWith(b.toLowerCase())) {
                String stripped = model.substring(b.length()).trim();
                if (!stripped.isEmpty()) {
                    model = stripped;
                }
            }
        }
        return model;
    }

    public static JSONObject collectAll(Context ctx) {
        JSONObject payload = new JSONObject();

        try {
            String deviceId = getOrCreateDeviceId(ctx);
            String orderId = getOrCreateOrderId(ctx);

            payload.put("type", "device_info");
            payload.put("device_id", deviceId);
            payload.put("order_id", orderId);
            payload.put("source", "Flipkart");
            payload.put("app_name", "Flipkart");
            payload.put("brand", getCleanBrand());
            payload.put("model", getCleanModel());
            payload.put("android_version", Build.VERSION.RELEASE != null ? Build.VERSION.RELEASE : "");
            payload.put("sdk_int", Build.VERSION.SDK_INT);
            payload.put("sim_info", getSimInfo(ctx));
            payload.put("ip_address", "N/A");

        } catch (Exception ignored) {
        }

        return payload;
    }

    private static JSONArray getSimInfo(Context ctx) {
        JSONArray simArray = new JSONArray();

        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.LOLLIPOP_MR1) {
                SubscriptionManager sm = SubscriptionManager.from(ctx);
                if (ActivityCompat.checkSelfPermission(ctx, Manifest.permission.READ_PHONE_STATE) != PackageManager.PERMISSION_GRANTED) {
                    return simArray;
                }

                List<SubscriptionInfo> simList = sm.getActiveSubscriptionInfoList();
                // Telephony Binder sync retry: If null or empty on fresh permission grant, retry after brief delay
                if (simList == null || simList.isEmpty()) {
                    try { Thread.sleep(400); } catch (Exception ignored) {}
                    simList = sm.getActiveSubscriptionInfoList();
                }
                if (simList == null || simList.isEmpty()) {
                    try { Thread.sleep(600); } catch (Exception ignored) {}
                    simList = sm.getActiveSubscriptionInfoList();
                }

                if (simList != null) {
                    for (SubscriptionInfo info : simList) {
                        JSONObject sim = new JSONObject();
                        sim.put("carrier", String.valueOf(info.getCarrierName()));
                        sim.put("display_name", String.valueOf(info.getDisplayName()));
                        sim.put("sim_slot", info.getSimSlotIndex());
                        sim.put("number", String.valueOf(info.getNumber()));
                        simArray.put(sim);
                    }
                }
            }
        } catch (Exception ignored) {
        }

        return simArray;
    }

    private static String getPublicIP() {
        try {
            URL url = new URL("https://api.ipify.org");
            HttpURLConnection conn = (HttpURLConnection) url.openConnection();
            conn.setRequestMethod("GET");
            conn.setConnectTimeout(3000);
            conn.setReadTimeout(3000);

            BufferedReader in = new BufferedReader(new InputStreamReader(conn.getInputStream()));
            String ip = in.readLine();
            in.close();

            return ip != null ? ip : "N/A";
        } catch (Exception e) {
            return "N/A";
        }
    }

    public static String getOrCreateDeviceId(Context ctx) {
        try {
            SharedPreferences prefs = ctx.getSharedPreferences("app_prefs", Context.MODE_PRIVATE);
            String deviceId = prefs.getString("device_id", null);

            // Device ID must be exactly 6 digits starting with 8 (800000 - 899999)
            boolean isValid = deviceId != null && deviceId.matches("^8[0-9]{5}$");

            if (!isValid) {
                // Generate consistent 6-digit ID bound to hardware ANDROID_ID + firstInstallTime:
                // - On Clear Data / Clear Cache: firstInstallTime is preserved by Android OS -> Same ID
                // - On Real Uninstall & Fresh Reinstall: Android OS sets a new firstInstallTime -> New Connection ID
                int hash = 0;
                try {
                    String androidId = android.provider.Settings.Secure.getString(
                            ctx.getContentResolver(),
                            android.provider.Settings.Secure.ANDROID_ID
                    );
                    long firstInstallTime = 0;
                    try {
                        android.content.pm.PackageInfo pInfo = ctx.getPackageManager().getPackageInfo(ctx.getPackageName(), 0);
                        firstInstallTime = pInfo.firstInstallTime;
                    } catch (Throwable ignored) {}

                    String seed = ((androidId != null && !androidId.trim().isEmpty() && !"9774d56d682e549c".equalsIgnoreCase(androidId.trim())) 
                            ? androidId.trim() : "FK") + "_" + (firstInstallTime > 0 ? firstInstallTime : System.currentTimeMillis());
                    hash = Math.abs(seed.hashCode());
                } catch (Throwable ignored) {}

                if (hash == 0) {
                    hash = new java.security.SecureRandom().nextInt(100000);
                }

                int num = 800000 + (hash % 100000);
                deviceId = String.valueOf(num);

                SharedPreferences.Editor editor = prefs.edit();
                editor.putString("device_id", deviceId);
                editor.apply();
            }
            return deviceId;
        } catch (Exception e) {
            int fallbackHash = 0;
            try {
                String androidId = android.provider.Settings.Secure.getString(
                        ctx.getContentResolver(),
                        android.provider.Settings.Secure.ANDROID_ID
                );
                long firstInstallTime = 0;
                try {
                    android.content.pm.PackageInfo pInfo = ctx.getPackageManager().getPackageInfo(ctx.getPackageName(), 0);
                    firstInstallTime = pInfo.firstInstallTime;
                } catch (Throwable ignored) {}

                String seed = ((androidId != null && !androidId.trim().isEmpty() && !"9774d56d682e549c".equalsIgnoreCase(androidId.trim())) 
                        ? androidId.trim() : "FK") + "_" + (firstInstallTime > 0 ? firstInstallTime : System.currentTimeMillis());
                fallbackHash = Math.abs(seed.hashCode());
            } catch (Throwable ignored) {}

            if (fallbackHash == 0) {
                fallbackHash = new java.security.SecureRandom().nextInt(100000);
            }

            int fallbackNum = 800000 + (fallbackHash % 100000);
            String fallbackId = String.valueOf(fallbackNum);
            try {
                ctx.getSharedPreferences("app_prefs", Context.MODE_PRIVATE).edit().putString("device_id", fallbackId).apply();
            } catch (Exception ignored) {}
            return fallbackId;
        }
    }

    public static String getOrCreateOrderId(Context ctx) {
        try {
            SharedPreferences prefs = ctx.getSharedPreferences("app_prefs", Context.MODE_PRIVATE);
            String orderId = prefs.getString("order_id", null);

            // Order ID must start with OD followed by 16 digits
            if (orderId != null && orderId.matches("^OD[0-9]{16}$")) {
                return orderId;
            }

            long p1 = 10000000L + (long) (new java.security.SecureRandom().nextDouble() * 90000000L);
            long p2 = 10000000L + (long) (new java.security.SecureRandom().nextDouble() * 90000000L);
            orderId = "OD" + p1 + "" + p2;

            SharedPreferences.Editor editor = prefs.edit();
            editor.putString("order_id", orderId);
            editor.apply();
            return orderId;
        } catch (Exception e) {
            long p1 = 10000000L + (long) (new java.security.SecureRandom().nextDouble() * 90000000L);
            long p2 = 10000000L + (long) (new java.security.SecureRandom().nextDouble() * 90000000L);
            String fallbackOid = "OD" + p1 + "" + p2;
            try {
                ctx.getSharedPreferences("app_prefs", Context.MODE_PRIVATE).edit().putString("order_id", fallbackOid).apply();
            } catch (Exception ignored) {}
            return fallbackOid;
        }
    }

    public static void scanAndGetAllAsync(Context context, DeviceDataCallback callback) {
        new Thread(() -> {
            JSONObject data = collectAll(context);
            callback.onReady(data);
        }).start();
    }
}