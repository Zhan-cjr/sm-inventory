package id.toserbaselamat.poskasir;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.PendingIntent;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothClass;
import android.bluetooth.BluetoothDevice;
import android.bluetooth.BluetoothSocket;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.SharedPreferences;
import android.hardware.usb.UsbConstants;
import android.hardware.usb.UsbDevice;
import android.hardware.usb.UsbDeviceConnection;
import android.hardware.usb.UsbEndpoint;
import android.hardware.usb.UsbInterface;
import android.hardware.usb.UsbManager;
import android.net.wifi.WifiInfo;
import android.net.wifi.WifiManager;
import android.os.Build;
import android.text.InputType;
import android.webkit.JavascriptInterface;
import android.webkit.WebView;
import android.widget.AdapterView;
import android.widget.ArrayAdapter;
import android.widget.Button;
import android.widget.CheckBox;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.Spinner;
import android.widget.TextView;
import android.widget.Toast;

import androidx.appcompat.app.AlertDialog;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.OutputStream;
import java.lang.reflect.Method;
import java.net.Inet4Address;
import java.net.InetAddress;
import java.net.InetSocketAddress;
import java.net.NetworkInterface;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.Collections;
import java.util.Enumeration;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.Set;
import java.util.UUID;
import java.util.concurrent.Callable;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;
import java.util.concurrent.ScheduledExecutorService;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;

public class EscPosPrinterBridge {
    private static final String PREFS = "sm_pos_printer_prefs";
    private static final String KEY_MODE = "printer_mode"; // BLUETOOTH | LAN | USB
    private static final String KEY_BT_ADDR = "bt_address";
    private static final String KEY_BT_NAME = "bt_name";
    private static final String KEY_USB_ID = "usb_vid_pid";
    private static final String KEY_LAN_IP = "lan_ip";
    private static final String KEY_LAN_PORT = "lan_port";
    private static final String KEY_PRINTER_ID = "selected_printer_id";
    private static final String KEY_PRINTER_LABEL = "selected_printer_label";
    private static final String KEY_SERVER_URL = "server_url";
    private static final String KEY_PRINT_MODE = "print_mode"; // TEXT | GRAPHIC
    private static final String KEY_RECEIPT_TYPE = "receipt_type"; // 1 | 2
    private static final String KEY_COLUMNS = "columns";
    private static final String KEY_FEED_LINES = "feed_lines";
    private static final String KEY_AUTO_PRINT = "auto_print";

    private static final String DEFAULT_SERVER_URL = "https://poskasir.toserbaselamat.id";
    private static final UUID SPP_UUID = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB");
    public static final String ACTION_USB_PERMISSION = "id.toserbaselamat.poskasir.USB_PERMISSION";

    private final Activity activity;
    private final WebView webView;
    private final SharedPreferences prefs;
    private final ExecutorService executor = Executors.newSingleThreadExecutor();
    private final ScheduledExecutorService scheduler = Executors.newSingleThreadScheduledExecutor();

    // Coalesce back-to-back openCashDrawer() + printRaw() into one atomic stream
    private final AtomicBoolean pendingDrawerKick = new AtomicBoolean(false);
    private volatile byte[] pendingUsbPayload = null;
    private final Map<String, String> discoveredBtDevices = Collections.synchronizedMap(new LinkedHashMap<>());
    private final List<String> discoveredLanPrinters = Collections.synchronizedList(new ArrayList<>());
    private BroadcastReceiver usbPermissionReceiver;
    private BroadcastReceiver btDiscoveryReceiver;

    public static class DetectedPrinterItem {
        public final String id;       // e.g. USB:1208:514, BT:DC:0D:30:11:22:33, LAN:192.168.1.200:9100
        public final String label;    // e.g. [USB] EPSON TM-T82 (04B8:0202)
        public final String mode;     // USB | BLUETOOTH | LAN
        public final String target;   // VID:PID | MAC | IP:Port

        public DetectedPrinterItem(String id, String label, String mode, String target) {
            this.id = id;
            this.label = label;
            this.mode = mode;
            this.target = target;
        }
    }

    public EscPosPrinterBridge(Activity activity, WebView webView) {
        this.activity = activity;
        this.webView = webView;
        this.prefs = activity.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
        registerUsbReceiver();
    }

    @SuppressLint("UnspecifiedRegisterReceiverFlag")
    private void registerUsbReceiver() {
        try {
            usbPermissionReceiver = new BroadcastReceiver() {
                @Override
                public void onReceive(Context context, Intent intent) {
                    if (ACTION_USB_PERMISSION.equals(intent.getAction())) {
                        UsbDevice device = intent.getParcelableExtra(UsbManager.EXTRA_DEVICE);
                        boolean granted = intent.getBooleanExtra(UsbManager.EXTRA_PERMISSION_GRANTED, false);
                        if (granted && device != null) {
                            showToast("Izin USB Printer aktif: " + getUsbDisplayName(device));
                            final byte[] payload = pendingUsbPayload;
                            pendingUsbPayload = null;
                            if (payload != null) {
                                executor.execute(() -> {
                                    try {
                                        sendViaUsb(payload);
                                    } catch (Exception e) {
                                        showToast("Gagal cetak USB: " + e.getMessage());
                                    }
                                });
                            }
                        } else {
                            pendingUsbPayload = null;
                            showToast("Izin USB Printer ditolak.");
                        }
                    } else if (UsbManager.ACTION_USB_DEVICE_ATTACHED.equals(intent.getAction())) {
                        UsbDevice device = intent.getParcelableExtra(UsbManager.EXTRA_DEVICE);
                        if (device != null && hasBulkOutEndpoint(device)) {
                            requestUsbPermissionIfNeeded(device);
                        }
                    }
                }
            };
            IntentFilter filter = new IntentFilter(ACTION_USB_PERMISSION);
            filter.addAction(UsbManager.ACTION_USB_DEVICE_ATTACHED);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                activity.registerReceiver(usbPermissionReceiver, filter, Context.RECEIVER_NOT_EXPORTED);
            } else {
                activity.registerReceiver(usbPermissionReceiver, filter);
            }
        } catch (Exception ignored) {}
    }

    public void onDestroy() {
        try {
            if (usbPermissionReceiver != null) activity.unregisterReceiver(usbPermissionReceiver);
        } catch (Exception ignored) {}
        try {
            if (btDiscoveryReceiver != null) activity.unregisterReceiver(btDiscoveryReceiver);
        } catch (Exception ignored) {}
    }

    /**
     * Proactively request USB permission on startup/resume if a USB printer is plugged in.
     */
    public void ensurePrinterReady() {
        try {
            UsbManager usbManager = (UsbManager) activity.getSystemService(Context.USB_SERVICE);
            if (usbManager == null) return;
            for (UsbDevice dev : usbManager.getDeviceList().values()) {
                if (isLikelyPrinter(dev) && !usbManager.hasPermission(dev)) {
                    requestUsbPermissionIfNeeded(dev);
                    break;
                }
            }
        } catch (Exception ignored) {}
    }

    private void requestUsbPermissionIfNeeded(UsbDevice dev) {
        try {
            UsbManager usbManager = (UsbManager) activity.getSystemService(Context.USB_SERVICE);
            if (usbManager == null || usbManager.hasPermission(dev)) return;
            Intent intent = new Intent(ACTION_USB_PERMISSION);
            intent.setPackage(activity.getPackageName());
            int flags = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S ? PendingIntent.FLAG_MUTABLE : 0;
            PendingIntent pi = PendingIntent.getBroadcast(activity, 0, intent, flags);
            usbManager.requestPermission(dev, pi);
        } catch (Exception ignored) {}
    }

    public String getServerUrl() {
        String saved = prefs.getString(KEY_SERVER_URL, DEFAULT_SERVER_URL);
        if (saved == null || saved.isEmpty() || "https://pos.toserbaselamat.id".equals(saved)) {
            prefs.edit().putString(KEY_SERVER_URL, DEFAULT_SERVER_URL).apply();
            return DEFAULT_SERVER_URL;
        }
        return saved;
    }

    public String getSelectedPrinterLabel() {
        String label = prefs.getString(KEY_PRINTER_LABEL, "");
        if (label != null && !label.isEmpty()) return label;
        List<DetectedPrinterItem> list = detectAllPrinters();
        if (!list.isEmpty()) {
            return list.get(0).label;
        }
        return prefs.getString(KEY_BT_NAME, "");
    }

    public String getPosPrinterSettingsJson() {
        try {
            JSONObject obj = new JSONObject();
            obj.put("autoPrint", prefs.getBoolean(KEY_AUTO_PRINT, true));
            obj.put("printMode", prefs.getString(KEY_PRINT_MODE, "TEXT"));
            obj.put("receiptType", prefs.getInt(KEY_RECEIPT_TYPE, 1));
            obj.put("columns", prefs.getInt(KEY_COLUMNS, 32));
            obj.put("feedLines", prefs.getInt(KEY_FEED_LINES, 4));
            obj.put("printerName", getSelectedPrinterLabel());
            obj.put("printerId", prefs.getString(KEY_PRINTER_ID, ""));
            return obj.toString();
        } catch (Exception e) {
            return "{\"autoPrint\":true,\"printMode\":\"TEXT\",\"receiptType\":1,\"columns\":32,\"feedLines\":4}";
        }
    }

    public void syncSettingsToWebView() {
        final String json = getPosPrinterSettingsJson();
        webView.post(() -> webView.evaluateJavascript(
            "try { localStorage.setItem('pos_printer_settings', JSON.stringify(" + json + ")); window.dispatchEvent(new Event('pos_printer_settings_updated')); } catch(e) {}",
            null
        ));
    }

    @JavascriptInterface
    public boolean isAvailable() {
        return true;
    }

    @JavascriptInterface
    public String getDetectedPrintersJson() {
        try {
            List<DetectedPrinterItem> items = detectAllPrinters();
            String currentId = getCurrentPrinterId(items);
            JSONArray arr = new JSONArray();
            for (DetectedPrinterItem item : items) {
                JSONObject o = new JSONObject();
                o.put("id", item.id);
                o.put("name", item.label);
                o.put("mode", item.mode);
                o.put("target", item.target);
                o.put("selected", item.id.equals(currentId));
                arr.put(o);
            }
            return arr.toString();
        } catch (Exception e) {
            return "[]";
        }
    }

    @JavascriptInterface
    public boolean selectPrinter(String printerId) {
        if (printerId == null || printerId.trim().isEmpty()) return false;
        List<DetectedPrinterItem> items = detectAllPrinters();
        for (DetectedPrinterItem item : items) {
            if (item.id.equals(printerId)) {
                applyDetectedPrinterSelection(item);
                syncSettingsToWebView();
                showToast("Printer dipilih: " + item.label);
                return true;
            }
        }
        return false;
    }

    @JavascriptInterface
    public void testPrintAndDrawer() {
        openCashDrawer();
        printRaw("TEST PRINTER SM POS KASIR\nPrinter: " + getSelectedPrinterLabel() + "\nLaci RJ11 & Cetak Struk OK\n--------------------------------\n");
    }

    private byte[] buildDrawerKickBytes() {
        return new byte[]{
            0x1B, 0x40,
            0x1B, 0x70, 0x00, 0x19, (byte) 0xFA,
            0x1B, 0x70, 0x01, 0x19, (byte) 0xFA
        };
    }

    @JavascriptInterface
    public boolean openCashDrawer() {
        // Set flag and wait 140ms: if printRaw() is called immediately after (e.g. checkout),
        // printRaw() will merge the drawer kick into the same socket stream to avoid collision!
        pendingDrawerKick.set(true);
        scheduler.schedule(() -> {
            if (pendingDrawerKick.compareAndSet(true, false)) {
                executor.execute(() -> {
                    try {
                        sendBytes(buildDrawerKickBytes());
                    } catch (Exception e) {
                        showToast("Gagal buka laci RJ11: " + e.getMessage());
                    }
                });
            }
        }, 140, TimeUnit.MILLISECONDS);
        return true;
    }

    @JavascriptInterface
    public boolean printRaw(String rawText) {
        final boolean includeDrawerKick = pendingDrawerKick.getAndSet(false);
        executor.execute(() -> {
            try {
                String finalText = rawText != null ? rawText : "";
                int receiptType = prefs.getInt(KEY_RECEIPT_TYPE, 1);

                // Match Desktop POS receiptType == 2 (Hemat / Header di Bawah)
                if (receiptType == 2 && !finalText.isEmpty()) {
                    String[] lines = finalText.split("\\r?\\n");
                    int dividerIndex = -1;
                    for (int i = 0; i < Math.min(15, lines.length); i++) {
                        if (lines[i].startsWith("---")) {
                            dividerIndex = i;
                            break;
                        }
                    }
                    if (dividerIndex != -1 && !lines[0].startsWith("Kasir:") && !lines[0].contains("*** COPY")) {
                        List<String> header = Arrays.asList(Arrays.copyOfRange(lines, 0, dividerIndex + 1));
                        List<String> body = new ArrayList<>(Arrays.asList(Arrays.copyOfRange(lines, dividerIndex + 1, lines.length)));
                        while (!body.isEmpty() && body.get(body.size() - 1).trim().isEmpty()) {
                            body.remove(body.size() - 1);
                        }
                        String feed = "\n \n \n \n \n \n";
                        finalText = joinLines(body) + feed + joinLines(header) + "\n.\n";
                    }
                }

                ByteArrayOutputStream out = new ByteArrayOutputStream();
                out.write(new byte[]{0x1B, 0x40}); // ESC @ Init
                if (includeDrawerKick) {
                    // Kick RJ11 drawer pin 2 & pin 5 in the exact same connection
                    out.write(new byte[]{0x1B, 0x70, 0x00, 0x19, (byte) 0xFA});
                    out.write(new byte[]{0x1B, 0x70, 0x01, 0x19, (byte) 0xFA});
                }
                if (!finalText.isEmpty()) {
                    out.write(finalText.replace("\r\n", "\n").getBytes(StandardCharsets.UTF_8));
                }
                out.write(new byte[]{0x0A, 0x0A, 0x0A});
                out.write(new byte[]{0x1D, 0x56, 0x42, 0x00}); // GS V 66 0 Partial Cut
                sendBytes(out.toByteArray());
            } catch (Exception e) {
                showToast("Gagal cetak struk: " + e.getMessage());
            }
        });
        return true;
    }

    private String joinLines(List<String> lines) {
        StringBuilder sb = new StringBuilder();
        for (int i = 0; i < lines.size(); i++) {
            if (i > 0) sb.append('\n');
            sb.append(lines.get(i));
        }
        return sb.toString();
    }

    @SuppressLint("MissingPermission")
    public List<DetectedPrinterItem> detectAllPrinters() {
        List<DetectedPrinterItem> result = new ArrayList<>();

        // 1. Detect USB OTG Printers
        try {
            UsbManager usbManager = (UsbManager) activity.getSystemService(Context.USB_SERVICE);
            if (usbManager != null) {
                for (UsbDevice dev : usbManager.getDeviceList().values()) {
                    if (hasBulkOutEndpoint(dev)) {
                        String vidPid = dev.getVendorId() + ":" + dev.getProductId();
                        String id = "USB:" + vidPid;
                        String label = "[USB] " + getUsbDisplayName(dev);
                        result.add(new DetectedPrinterItem(id, label, "USB", vidPid));
                    }
                }
            }
        } catch (Exception ignored) {}

        // 2. Detect Paired + Discovered Bluetooth Devices
        Map<String, String> btMap = new LinkedHashMap<>();
        BluetoothAdapter btAdapter = BluetoothAdapter.getDefaultAdapter();
        if (btAdapter != null) {
            try {
                Set<BluetoothDevice> paired = btAdapter.getBondedDevices();
                if (paired != null) {
                    // First add explicit printer-class or printer-named devices, then all other paired devices
                    List<BluetoothDevice> sorted = new ArrayList<>(paired);
                    sorted.sort((a, b) -> Boolean.compare(isLikelyBtPrinter(b), isLikelyBtPrinter(a)));
                    for (BluetoothDevice dev : sorted) {
                        String name = dev.getName() != null && !dev.getName().isEmpty() ? dev.getName() : "Printer BT";
                        btMap.put(dev.getAddress(), name + " (" + dev.getAddress() + ")");
                    }
                }
            } catch (SecurityException ignored) {}
        }
        synchronized (discoveredBtDevices) {
            for (Map.Entry<String, String> entry : discoveredBtDevices.entrySet()) {
                if (!btMap.containsKey(entry.getKey())) {
                    btMap.put(entry.getKey(), entry.getValue());
                }
            }
        }
        for (Map.Entry<String, String> entry : btMap.entrySet()) {
            String addr = entry.getKey();
            String id = "BT:" + addr;
            String label = "[Bluetooth] " + entry.getValue();
            result.add(new DetectedPrinterItem(id, label, "BLUETOOTH", addr));
        }

        // 3. Detect Configured & Discovered LAN Printers (Port 9100)
        String savedIp = prefs.getString(KEY_LAN_IP, "");
        int savedPort = prefs.getInt(KEY_LAN_PORT, 9100);
        List<String> lanTargets = new ArrayList<>();
        if (savedIp != null && !savedIp.trim().isEmpty()) {
            lanTargets.add(savedIp.trim() + ":" + savedPort);
        }
        synchronized (discoveredLanPrinters) {
            for (String hostPort : discoveredLanPrinters) {
                if (!lanTargets.contains(hostPort)) {
                    lanTargets.add(hostPort);
                }
            }
        }
        for (String hostPort : lanTargets) {
            String id = "LAN:" + hostPort;
            String label = "[LAN/Wi-Fi] Printer Network (" + hostPort + ")";
            result.add(new DetectedPrinterItem(id, label, "LAN", hostPort));
        }

        return result;
    }

    @SuppressLint("MissingPermission")
    private boolean isLikelyBtPrinter(BluetoothDevice dev) {
        try {
            String name = dev.getName() != null ? dev.getName().toLowerCase() : "";
            if (name.contains("print") || name.contains("pos") || name.contains("rpp") || name.contains("mpt")
                || name.contains("tm-") || name.contains("epson") || name.contains("xp-") || name.contains("bt")
                || name.contains("58") || name.contains("80") || name.contains("vsc") || name.contains("iware")
                || name.contains("blueprint") || name.contains("eppos")) {
                return true;
            }
            BluetoothClass btClass = dev.getBluetoothClass();
            if (btClass != null && btClass.getMajorDeviceClass() == BluetoothClass.Device.Major.IMAGING) {
                return true;
            }
        } catch (Exception ignored) {}
        return false;
    }

    private String getUsbDisplayName(UsbDevice dev) {
        StringBuilder sb = new StringBuilder();
        try {
            String mfg = dev.getManufacturerName();
            String prod = dev.getProductName();
            if (mfg != null && !mfg.trim().isEmpty()) {
                sb.append(mfg.trim()).append(" ");
            }
            if (prod != null && !prod.trim().isEmpty()) {
                sb.append(prod.trim());
            }
        } catch (Exception ignored) {}
        String name = sb.toString().trim();
        if (name.isEmpty()) {
            name = isLikelyPrinter(dev) ? "USB Thermal Printer" : "USB POS Device";
        }
        return String.format("%s (%04X:%04X)", name, dev.getVendorId(), dev.getProductId());
    }

    private boolean isLikelyPrinter(UsbDevice dev) {
        if (dev.getDeviceClass() == UsbConstants.USB_CLASS_PRINTER) return true;
        for (int i = 0; i < dev.getInterfaceCount(); i++) {
            if (dev.getInterface(i).getInterfaceClass() == UsbConstants.USB_CLASS_PRINTER) {
                return true;
            }
        }
        return hasBulkOutEndpoint(dev);
    }

    private boolean hasBulkOutEndpoint(UsbDevice dev) {
        for (int i = 0; i < dev.getInterfaceCount(); i++) {
            UsbInterface intf = dev.getInterface(i);
            for (int e = 0; e < intf.getEndpointCount(); e++) {
                UsbEndpoint ep = intf.getEndpoint(e);
                if (ep.getType() == UsbConstants.USB_ENDPOINT_XFER_BULK && ep.getDirection() == UsbConstants.USB_DIR_OUT) {
                    return true;
                }
            }
        }
        return false;
    }

    private String getCurrentPrinterId(List<DetectedPrinterItem> items) {
        String savedId = prefs.getString(KEY_PRINTER_ID, "");
        if (savedId != null && !savedId.isEmpty()) {
            for (DetectedPrinterItem item : items) {
                if (item.id.equals(savedId)) return savedId;
            }
        }
        String mode = prefs.getString(KEY_MODE, "BLUETOOTH");
        if ("USB".equals(mode)) {
            String usbId = prefs.getString(KEY_USB_ID, "");
            for (DetectedPrinterItem item : items) {
                if ("USB".equals(item.mode) && (usbId.isEmpty() || usbId.equals(item.target))) {
                    return item.id;
                }
            }
        } else if ("BLUETOOTH".equals(mode)) {
            String btAddr = prefs.getString(KEY_BT_ADDR, "");
            for (DetectedPrinterItem item : items) {
                if ("BLUETOOTH".equals(item.mode) && item.target.equals(btAddr)) {
                    return item.id;
                }
            }
        } else if ("LAN".equals(mode)) {
            String lanIp = prefs.getString(KEY_LAN_IP, "");
            int lanPort = prefs.getInt(KEY_LAN_PORT, 9100);
            String target = lanIp + ":" + lanPort;
            for (DetectedPrinterItem item : items) {
                if ("LAN".equals(item.mode) && item.target.equals(target)) {
                    return item.id;
                }
            }
        }
        return items.isEmpty() ? "" : items.get(0).id;
    }

    private void applyDetectedPrinterSelection(DetectedPrinterItem item) {
        if (item == null) return;
        SharedPreferences.Editor ed = prefs.edit()
            .putString(KEY_PRINTER_ID, item.id)
            .putString(KEY_PRINTER_LABEL, item.label)
            .putString(KEY_MODE, item.mode);

        if ("USB".equals(item.mode)) {
            ed.putString(KEY_USB_ID, item.target);
            // Also request USB permission immediately
            UsbManager usbManager = (UsbManager) activity.getSystemService(Context.USB_SERVICE);
            if (usbManager != null) {
                for (UsbDevice dev : usbManager.getDeviceList().values()) {
                    String vidPid = dev.getVendorId() + ":" + dev.getProductId();
                    if (vidPid.equals(item.target)) {
                        requestUsbPermissionIfNeeded(dev);
                        break;
                    }
                }
            }
        } else if ("BLUETOOTH".equals(item.mode)) {
            ed.putString(KEY_BT_ADDR, item.target);
            ed.putString(KEY_BT_NAME, item.label);
        } else if ("LAN".equals(item.mode)) {
            String[] parts = item.target.split(":");
            ed.putString(KEY_LAN_IP, parts[0]);
            if (parts.length > 1) {
                ed.putInt(KEY_LAN_PORT, parseIntSafe(parts[1], 9100));
            }
        }
        ed.apply();
    }

    @JavascriptInterface
    public void openPrinterSettings() {
        activity.runOnUiThread(this::showSettingsDialog);
    }

    @SuppressLint({"MissingPermission", "UnspecifiedRegisterReceiverFlag"})
    private void showSettingsDialog() {
        LinearLayout layout = new LinearLayout(activity);
        layout.setOrientation(LinearLayout.VERTICAL);
        int pad = (int) (18 * activity.getResources().getDisplayMetrics().density);
        layout.setPadding(pad, pad, pad, pad);

        // 1. URL Server POS
        TextView urlLabel = new TextView(activity);
        urlLabel.setText("URL POS Kasir:");
        layout.addView(urlLabel);

        EditText urlInput = new EditText(activity);
        urlInput.setHint("https://poskasir.toserbaselamat.id");
        urlInput.setText(getServerUrl());
        layout.addView(urlInput);

        // 2. Unified Detected Printers Dropdown (Like Desktop POS!)
        TextView detectedLabel = new TextView(activity);
        detectedLabel.setText("\nPilih Printer Terdeteksi (USB / Bluetooth / LAN):");
        layout.addView(detectedLabel);

        final List<DetectedPrinterItem> detectedItems = new ArrayList<>();
        final List<String> detectedLabels = new ArrayList<>();
        final Spinner detectedSpinner = new Spinner(activity);
        final ArrayAdapter<String> detectedAdapter = new ArrayAdapter<>(
            activity,
            android.R.layout.simple_spinner_dropdown_item,
            detectedLabels
        );
        detectedSpinner.setAdapter(detectedAdapter);
        layout.addView(detectedSpinner);

        // Manual mode & LAN overrides
        TextView modeLabel = new TextView(activity);
        modeLabel.setText("\nMetode Koneksi Printer (Otomatis dari Pilihan / Manual):");
        layout.addView(modeLabel);

        final Spinner modeSpinner = new Spinner(activity);
        final String[] modes = {"BLUETOOTH", "USB", "LAN"};
        modeSpinner.setAdapter(new ArrayAdapter<>(activity, android.R.layout.simple_spinner_dropdown_item, modes));
        String currentMode = prefs.getString(KEY_MODE, "BLUETOOTH");
        for (int i = 0; i < modes.length; i++) {
            if (modes[i].equals(currentMode)) modeSpinner.setSelection(i);
        }
        layout.addView(modeSpinner);

        TextView lanLabel = new TextView(activity);
        lanLabel.setText("\nIP & Port Printer LAN/Wi-Fi (Opsional jika pakai LAN):");
        layout.addView(lanLabel);

        final EditText ipInput = new EditText(activity);
        ipInput.setHint("Contoh: 192.168.1.200");
        ipInput.setText(prefs.getString(KEY_LAN_IP, ""));
        layout.addView(ipInput);

        final EditText portInput = new EditText(activity);
        portInput.setHint("Port (default 9100)");
        portInput.setInputType(InputType.TYPE_CLASS_NUMBER);
        portInput.setText(String.valueOf(prefs.getInt(KEY_LAN_PORT, 9100)));
        layout.addView(portInput);

        final Runnable refreshDetectedList = () -> {
            detectedItems.clear();
            detectedItems.addAll(detectAllPrinters());
            detectedLabels.clear();
            if (detectedItems.isEmpty()) {
                detectedLabels.add("-- Tidak ada printer terdeteksi (Tekan Scan) --");
            } else {
                for (DetectedPrinterItem item : detectedItems) {
                    detectedLabels.add(item.label);
                }
            }
            detectedAdapter.notifyDataSetChanged();
            String currentId = getCurrentPrinterId(detectedItems);
            for (int i = 0; i < detectedItems.size(); i++) {
                if (detectedItems.get(i).id.equals(currentId)) {
                    detectedSpinner.setSelection(i);
                    break;
                }
            }
        };
        refreshDetectedList.run();

        detectedSpinner.setOnItemSelectedListener(new AdapterView.OnItemSelectedListener() {
            @Override
            public void onItemSelected(AdapterView<?> parent, android.view.View view, int position, long id) {
                if (position >= 0 && position < detectedItems.size()) {
                    DetectedPrinterItem item = detectedItems.get(position);
                    for (int i = 0; i < modes.length; i++) {
                        if (modes[i].equals(item.mode)) {
                            modeSpinner.setSelection(i);
                            break;
                        }
                    }
                    if ("LAN".equals(item.mode)) {
                        String[] parts = item.target.split(":");
                        ipInput.setText(parts[0]);
                        if (parts.length > 1) portInput.setText(parts[1]);
                    } else if ("USB".equals(item.mode)) {
                        ensurePrinterReady();
                    }
                }
            }

            @Override
            public void onNothingSelected(AdapterView<?> parent) {}
        });

        Button scanBtn = new Button(activity);
        scanBtn.setText("Scan / Refresh Daftar Printer (USB, BT & LAN)");
        scanBtn.setOnClickListener(v -> {
            scanBtn.setEnabled(false);
            scanBtn.setText("Sedang memindai printer...");
            ensurePrinterReady();
            scanBluetoothAndLanPrinters(() -> activity.runOnUiThread(() -> {
                refreshDetectedList.run();
                scanBtn.setEnabled(true);
                scanBtn.setText("Scan / Refresh Daftar Printer (USB, BT & LAN)");
                showToast("Ditemukan " + detectedItems.size() + " printer.");
            }));
        });
        layout.addView(scanBtn);

        // 5. Mode Cetak (TEXT / GRAPHIC)
        TextView printModeLabel = new TextView(activity);
        printModeLabel.setText("\nMode Cetak:");
        layout.addView(printModeLabel);

        Spinner printModeSpinner = new Spinner(activity);
        String[] printModeLabels = {"Teks (Cepat - ESC/POS & Buka Laci)", "Grafis (Preview Browser)"};
        String[] printModeValues = {"TEXT", "GRAPHIC"};
        printModeSpinner.setAdapter(new ArrayAdapter<>(activity, android.R.layout.simple_spinner_dropdown_item, printModeLabels));
        if ("GRAPHIC".equals(prefs.getString(KEY_PRINT_MODE, "TEXT"))) {
            printModeSpinner.setSelection(1);
        }
        layout.addView(printModeSpinner);

        // 6. Format Struk (Header di Atas / Header di Bawah)
        TextView receiptTypeLabel = new TextView(activity);
        receiptTypeLabel.setText("\nFormat Struk (Posisi Header):");
        layout.addView(receiptTypeLabel);

        Spinner receiptTypeSpinner = new Spinner(activity);
        String[] receiptTypeLabels = {"Standar (Header di Atas)", "Hemat (Header di Bawah)"};
        receiptTypeSpinner.setAdapter(new ArrayAdapter<>(activity, android.R.layout.simple_spinner_dropdown_item, receiptTypeLabels));
        if (prefs.getInt(KEY_RECEIPT_TYPE, 1) == 2) {
            receiptTypeSpinner.setSelection(1);
        }
        layout.addView(receiptTypeSpinner);

        // 7. Lebar Kolom & Feed Kertas
        TextView colLabel = new TextView(activity);
        colLabel.setText("\nLebar Huruf / Kolom (32 untuk 58mm, 40/48 untuk 80mm):");
        layout.addView(colLabel);

        EditText colInput = new EditText(activity);
        colInput.setInputType(InputType.TYPE_CLASS_NUMBER);
        colInput.setText(String.valueOf(prefs.getInt(KEY_COLUMNS, 32)));
        layout.addView(colInput);

        TextView feedLabel = new TextView(activity);
        feedLabel.setText("\nFeed Kertas (Baris Kosong Bawah):");
        layout.addView(feedLabel);

        EditText feedInput = new EditText(activity);
        feedInput.setInputType(InputType.TYPE_CLASS_NUMBER);
        feedInput.setText(String.valueOf(prefs.getInt(KEY_FEED_LINES, 4)));
        layout.addView(feedInput);

        // 8. Cetak Langsung (Tanpa Preview)
        CheckBox autoPrintCheck = new CheckBox(activity);
        autoPrintCheck.setText("Cetak Langsung (Tanpa Preview)");
        autoPrintCheck.setChecked(prefs.getBoolean(KEY_AUTO_PRINT, true));
        layout.addView(autoPrintCheck);

        ScrollView scroll = new ScrollView(activity);
        scroll.addView(layout);

        final Runnable saveCurrentSelections = () -> {
            int detPos = detectedSpinner.getSelectedItemPosition();
            if (detPos >= 0 && detPos < detectedItems.size()) {
                applyDetectedPrinterSelection(detectedItems.get(detPos));
            }
            String selMode = modes[modeSpinner.getSelectedItemPosition()];
            int port = parseIntSafe(portInput.getText().toString(), 9100);
            int cols = parseIntSafe(colInput.getText().toString(), 32);
            int feed = parseIntSafe(feedInput.getText().toString(), 4);
            String pMode = printModeValues[printModeSpinner.getSelectedItemPosition()];
            int rType = receiptTypeSpinner.getSelectedItemPosition() == 1 ? 2 : 1;
            boolean autoP = autoPrintCheck.isChecked();
            String lanIp = ipInput.getText().toString().trim();

            SharedPreferences.Editor ed = prefs.edit()
                .putString(KEY_MODE, selMode)
                .putString(KEY_LAN_IP, lanIp)
                .putInt(KEY_LAN_PORT, port)
                .putString(KEY_PRINT_MODE, pMode)
                .putInt(KEY_RECEIPT_TYPE, rType)
                .putInt(KEY_COLUMNS, cols)
                .putInt(KEY_FEED_LINES, feed)
                .putBoolean(KEY_AUTO_PRINT, autoP);

            if ("LAN".equals(selMode) && !lanIp.isEmpty()) {
                ed.putString(KEY_PRINTER_ID, "LAN:" + lanIp + ":" + port);
                ed.putString(KEY_PRINTER_LABEL, "[LAN/Wi-Fi] Printer Network (" + lanIp + ":" + port + ")");
            }
            ed.apply();
            syncSettingsToWebView();
        };

        new AlertDialog.Builder(activity)
            .setTitle("Pengaturan POS & Printer")
            .setView(scroll)
            .setPositiveButton("Simpan & Jalankan", (d, w) -> {
                saveCurrentSelections.run();
                String newUrl = normalizeUrl(urlInput.getText().toString().trim());
                boolean urlChanged = !newUrl.equals(getServerUrl());
                prefs.edit().putString(KEY_SERVER_URL, newUrl).apply();

                showToast("Pengaturan tersimpan: " + getSelectedPrinterLabel());
                String currentWebUrl = webView.getUrl();
                if (urlChanged || currentWebUrl == null || currentWebUrl.startsWith("about:") || currentWebUrl.startsWith("data:")) {
                    String finalUrl = newUrl;
                    webView.post(() -> webView.loadUrl(finalUrl));
                }
            })
            .setNeutralButton("Test Print & Laci", (d, w) -> {
                saveCurrentSelections.run();
                testPrintAndDrawer();
            })
            .setNegativeButton("Tutup", null)
            .show();
    }

    @SuppressLint({"MissingPermission", "UnspecifiedRegisterReceiverFlag"})
    private void scanBluetoothAndLanPrinters(Runnable onComplete) {
        // 1. Trigger short Bluetooth discovery for nearby unpaired/paired thermal printers
        try {
            BluetoothAdapter btAdapter = BluetoothAdapter.getDefaultAdapter();
            if (btAdapter != null && btAdapter.isEnabled()) {
                if (btDiscoveryReceiver == null) {
                    btDiscoveryReceiver = new BroadcastReceiver() {
                        @Override
                        public void onReceive(Context context, Intent intent) {
                            if (BluetoothDevice.ACTION_FOUND.equals(intent.getAction())) {
                                BluetoothDevice device = intent.getParcelableExtra(BluetoothDevice.EXTRA_DEVICE);
                                if (device != null && device.getAddress() != null) {
                                    String name = device.getName();
                                    if (name != null && !name.trim().isEmpty()) {
                                        discoveredBtDevices.put(device.getAddress(), name.trim() + " (" + device.getAddress() + ")");
                                    }
                                }
                            }
                        }
                    };
                    IntentFilter filter = new IntentFilter(BluetoothDevice.ACTION_FOUND);
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                        activity.registerReceiver(btDiscoveryReceiver, filter, Context.RECEIVER_EXPORTED);
                    } else {
                        activity.registerReceiver(btDiscoveryReceiver, filter);
                    }
                }
                if (btAdapter.isDiscovering()) btAdapter.cancelDiscovery();
                btAdapter.startDiscovery();
            }
        } catch (Exception ignored) {}

        // 2. Scan local Wi-Fi /24 subnet for port 9100 thermal printers in parallel (~1.2s)
        new Thread(() -> {
            try {
                String subnetPrefix = getLocalSubnetPrefix();
                if (subnetPrefix != null) {
                    ExecutorService pool = Executors.newFixedThreadPool(32);
                    List<Callable<String>> tasks = new ArrayList<>();
                    for (int i = 1; i <= 254; i++) {
                        final String host = subnetPrefix + "." + i;
                        tasks.add(() -> {
                            try (Socket s = new Socket()) {
                                s.connect(new InetSocketAddress(host, 9100), 180);
                                return host + ":9100";
                            } catch (Exception e) {
                                return null;
                            }
                        });
                    }
                    List<Future<String>> futures = pool.invokeAll(tasks, 2200, TimeUnit.MILLISECONDS);
                    for (Future<String> f : futures) {
                        if (f.isDone() && !f.isCancelled()) {
                            try {
                                String found = f.get();
                                if (found != null && !discoveredLanPrinters.contains(found)) {
                                    discoveredLanPrinters.add(found);
                                }
                            } catch (Exception ignored) {}
                        }
                    }
                    pool.shutdownNow();
                } else {
                    Thread.sleep(1500);
                }
            } catch (Exception ignored) {
            } finally {
                try {
                    BluetoothAdapter btAdapter = BluetoothAdapter.getDefaultAdapter();
                    if (btAdapter != null && btAdapter.isDiscovering()) {
                        btAdapter.cancelDiscovery();
                    }
                } catch (Exception ignored) {}
                if (onComplete != null) onComplete.run();
            }
        }).start();
    }

    private String getLocalSubnetPrefix() {
        try {
            WifiManager wm = (WifiManager) activity.getApplicationContext().getSystemService(Context.WIFI_SERVICE);
            if (wm != null) {
                WifiInfo info = wm.getConnectionInfo();
                int ip = info != null ? info.getIpAddress() : 0;
                if (ip != 0) {
                    return String.format("%d.%d.%d", (ip & 0xff), (ip >> 8 & 0xff), (ip >> 16 & 0xff));
                }
            }
            Enumeration<NetworkInterface> interfaces = NetworkInterface.getNetworkInterfaces();
            while (interfaces.hasMoreElements()) {
                NetworkInterface nif = interfaces.nextElement();
                if (nif.isLoopback() || !nif.isUp()) continue;
                Enumeration<InetAddress> addrs = nif.getInetAddresses();
                while (addrs.hasMoreElements()) {
                    InetAddress addr = addrs.nextElement();
                    if (addr instanceof Inet4Address && !addr.isLoopbackAddress()) {
                        String host = addr.getHostAddress();
                        if (host != null && host.contains(".")) {
                            return host.substring(0, host.lastIndexOf('.'));
                        }
                    }
                }
            }
        } catch (Exception ignored) {}
        return null;
    }

    private int parseIntSafe(String raw, int fallback) {
        try {
            return Integer.parseInt(raw.trim());
        } catch (Exception e) {
            return fallback;
        }
    }

    private void sendBytes(byte[] data) throws Exception {
        String mode = prefs.getString(KEY_MODE, "BLUETOOTH");

        // Smart auto-fallback: if configured mode is BLUETOOTH without address (or fails)
        // and a USB printer is physically attached to the tablet, use USB automatically!
        if ("BLUETOOTH".equals(mode) && prefs.getString(KEY_BT_ADDR, "").isEmpty()) {
            UsbManager usbManager = (UsbManager) activity.getSystemService(Context.USB_SERVICE);
            if (usbManager != null && !usbManager.getDeviceList().isEmpty()) {
                for (UsbDevice dev : usbManager.getDeviceList().values()) {
                    if (isLikelyPrinter(dev)) {
                        sendViaUsb(data);
                        return;
                    }
                }
            }
        }

        switch (mode) {
            case "LAN":
                sendViaLan(data);
                break;
            case "USB":
                sendViaUsb(data);
                break;
            default:
                sendViaBluetooth(data);
                break;
        }
    }

    @SuppressLint("MissingPermission")
    private void sendViaBluetooth(byte[] data) throws Exception {
        BluetoothAdapter adapter = BluetoothAdapter.getDefaultAdapter();
        if (adapter == null || !adapter.isEnabled()) {
            throw new IllegalStateException("Bluetooth tablet belum aktif.");
        }
        if (adapter.isDiscovering()) {
            adapter.cancelDiscovery();
        }

        String addr = prefs.getString(KEY_BT_ADDR, "");
        if (addr.isEmpty()) {
            // Auto-pick first paired printer if available
            Set<BluetoothDevice> paired = adapter.getBondedDevices();
            if (paired != null && !paired.isEmpty()) {
                for (BluetoothDevice dev : paired) {
                    if (isLikelyBtPrinter(dev)) {
                        addr = dev.getAddress();
                        break;
                    }
                }
                if (addr.isEmpty()) {
                    addr = paired.iterator().next().getAddress();
                }
                prefs.edit().putString(KEY_BT_ADDR, addr).apply();
            }
        }

        if (addr.isEmpty()) {
            throw new IllegalStateException("Printer Bluetooth belum dipilih di Pengaturan Printer.");
        }

        BluetoothDevice device = adapter.getRemoteDevice(addr);
        BluetoothSocket socket = null;
        Exception lastErr = null;

        // 3-Stage RFCOMM connection fallback (Standard -> Insecure -> Reflection Channel 1)
        for (int attempt = 1; attempt <= 3; attempt++) {
            try {
                if (attempt == 1) {
                    socket = device.createRfcommSocketToServiceRecord(SPP_UUID);
                } else if (attempt == 2) {
                    socket = device.createInsecureRfcommSocketToServiceRecord(SPP_UUID);
                } else {
                    Method m = device.getClass().getMethod("createRfcommSocket", int.class);
                    socket = (BluetoothSocket) m.invoke(device, 1);
                }
                if (socket != null) {
                    socket.connect();
                    break;
                }
            } catch (Exception e) {
                lastErr = e;
                try {
                    if (socket != null) socket.close();
                } catch (Exception ignored) {}
                socket = null;
                Thread.sleep(150);
            }
        }

        if (socket == null || !socket.isConnected()) {
            throw new IllegalStateException("Gagal terhubung ke printer Bluetooth (" + addr + "): "
                + (lastErr != null ? lastErr.getMessage() : "Koneksi ditolak"));
        }

        try {
            OutputStream os = socket.getOutputStream();
            int offset = 0;
            int chunkSize = 1024;
            while (offset < data.length) {
                int len = Math.min(chunkSize, data.length - offset);
                os.write(data, offset, len);
                os.flush();
                offset += len;
                if (offset < data.length) {
                    Thread.sleep(20);
                }
            }
            // Wait 250ms before closing RFCOMM socket so printer hardware finishes draining buffer
            Thread.sleep(250);
        } finally {
            try {
                socket.close();
            } catch (Exception ignored) {}
        }
    }

    private void sendViaLan(byte[] data) throws Exception {
        String ip = prefs.getString(KEY_LAN_IP, "");
        int port = prefs.getInt(KEY_LAN_PORT, 9100);
        if (ip.isEmpty()) {
            throw new IllegalStateException("IP Printer LAN belum diisi di Pengaturan Printer.");
        }
        try (Socket socket = new Socket()) {
            socket.connect(new InetSocketAddress(ip, port), 3500);
            OutputStream os = socket.getOutputStream();
            os.write(data);
            os.flush();
            Thread.sleep(120);
        }
    }

    private void sendViaUsb(byte[] data) throws Exception {
        UsbManager usbManager = (UsbManager) activity.getSystemService(Context.USB_SERVICE);
        if (usbManager == null || usbManager.getDeviceList().isEmpty()) {
            throw new IllegalStateException("Tidak ada printer USB OTG yang terdeteksi.");
        }

        String preferredVidPid = prefs.getString(KEY_USB_ID, "");
        UsbDevice target = null;
        UsbInterface targetIntf = null;
        UsbEndpoint targetEp = null;

        // Pass 1: Match preferred VID:PID or explicit USB_CLASS_PRINTER (Class 7)
        for (int pass = 1; pass <= 2 && target == null; pass++) {
            for (UsbDevice dev : usbManager.getDeviceList().values()) {
                String vidPid = dev.getVendorId() + ":" + dev.getProductId();
                if (pass == 1) {
                    boolean matchesPref = !preferredVidPid.isEmpty() && preferredVidPid.equals(vidPid);
                    boolean isPrinterClass = isExplicitPrinterClass(dev);
                    if (!matchesPref && !isPrinterClass) continue;
                }
                for (int i = 0; i < dev.getInterfaceCount(); i++) {
                    UsbInterface intf = dev.getInterface(i);
                    if (pass == 1 && !preferredVidPid.equals(vidPid)
                        && dev.getDeviceClass() != UsbConstants.USB_CLASS_PRINTER
                        && intf.getInterfaceClass() != UsbConstants.USB_CLASS_PRINTER) {
                        continue;
                    }
                    for (int e = 0; e < intf.getEndpointCount(); e++) {
                        UsbEndpoint ep = intf.getEndpoint(e);
                        if (ep.getType() == UsbConstants.USB_ENDPOINT_XFER_BULK && ep.getDirection() == UsbConstants.USB_DIR_OUT) {
                            target = dev;
                            targetIntf = intf;
                            targetEp = ep;
                            break;
                        }
                    }
                    if (target != null) break;
                }
                if (target != null) break;
            }
        }

        if (target == null) {
            throw new IllegalStateException("Endpoint printer USB tidak ditemukan.");
        }

        if (!usbManager.hasPermission(target)) {
            pendingUsbPayload = data;
            requestUsbPermissionIfNeeded(target);
            showToast("Setujui izin USB Printer di layar, lalu cetakan akan otomatis dilanjutkan.");
            return;
        }

        UsbDeviceConnection conn = usbManager.openDevice(target);
        if (conn == null) {
            throw new IllegalStateException("Gagal membuka koneksi USB printer.");
        }
        try {
            if (!conn.claimInterface(targetIntf, true)) {
                throw new IllegalStateException("Gagal mengklaim interface USB printer.");
            }
            // Send in 4096-byte chunks for reliable USB bulk transfer across all Android controllers
            int offset = 0;
            int chunkSize = 4096;
            while (offset < data.length) {
                int len = Math.min(chunkSize, data.length - offset);
                byte[] chunk = Arrays.copyOfRange(data, offset, offset + len);
                int transferred = conn.bulkTransfer(targetEp, chunk, chunk.length, 4000);
                if (transferred < 0) {
                    throw new IllegalStateException("Transfer data ke USB printer gagal (kode " + transferred + ").");
                }
                offset += len;
            }
        } finally {
            try {
                conn.releaseInterface(targetIntf);
            } catch (Exception ignored) {}
            try {
                conn.close();
            } catch (Exception ignored) {}
        }
    }

    private boolean isExplicitPrinterClass(UsbDevice dev) {
        if (dev.getDeviceClass() == UsbConstants.USB_CLASS_PRINTER) return true;
        for (int i = 0; i < dev.getInterfaceCount(); i++) {
            if (dev.getInterface(i).getInterfaceClass() == UsbConstants.USB_CLASS_PRINTER) {
                return true;
            }
        }
        return false;
    }

    private String normalizeUrl(String raw) {
        if (raw == null || raw.isEmpty()) return DEFAULT_SERVER_URL;
        if (raw.startsWith("http://") || raw.startsWith("https://")) return raw;
        if (raw.startsWith("192.168.") || raw.startsWith("10.") || raw.startsWith("172.") || raw.startsWith("localhost")) {
            return "http://" + raw;
        }
        return "https://" + raw;
    }

    private void showToast(String msg) {
        activity.runOnUiThread(() -> Toast.makeText(activity, msg, Toast.LENGTH_LONG).show());
    }
}
