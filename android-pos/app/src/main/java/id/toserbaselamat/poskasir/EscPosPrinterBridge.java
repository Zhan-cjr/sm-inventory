package id.toserbaselamat.poskasir;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.PendingIntent;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothDevice;
import android.bluetooth.BluetoothSocket;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.hardware.usb.UsbConstants;
import android.hardware.usb.UsbDevice;
import android.hardware.usb.UsbDeviceConnection;
import android.hardware.usb.UsbEndpoint;
import android.hardware.usb.UsbInterface;
import android.hardware.usb.UsbManager;
import android.os.Build;
import android.text.InputType;
import android.webkit.JavascriptInterface;
import android.webkit.WebView;
import android.widget.ArrayAdapter;
import android.widget.CheckBox;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.Spinner;
import android.widget.TextView;
import android.widget.Toast;

import androidx.appcompat.app.AlertDialog;

import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.OutputStream;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;
import java.util.Set;
import java.util.UUID;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

public class EscPosPrinterBridge {
    private static final String PREFS = "sm_pos_printer_prefs";
    private static final String KEY_MODE = "printer_mode"; // BLUETOOTH | LAN | USB
    private static final String KEY_BT_ADDR = "bt_address";
    private static final String KEY_BT_NAME = "bt_name";
    private static final String KEY_LAN_IP = "lan_ip";
    private static final String KEY_LAN_PORT = "lan_port";
    private static final String KEY_SERVER_URL = "server_url";
    private static final String KEY_PRINT_MODE = "print_mode"; // TEXT | GRAPHIC
    private static final String KEY_RECEIPT_TYPE = "receipt_type"; // 1 | 2
    private static final String KEY_COLUMNS = "columns";
    private static final String KEY_FEED_LINES = "feed_lines";
    private static final String KEY_AUTO_PRINT = "auto_print";

    private static final String DEFAULT_SERVER_URL = "https://poskasir.toserbaselamat.id";
    private static final UUID SPP_UUID = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB");
    private static final String ACTION_USB_PERMISSION = "id.toserbaselamat.poskasir.USB_PERMISSION";

    private final Activity activity;
    private final WebView webView;
    private final SharedPreferences prefs;
    private final ExecutorService executor = Executors.newSingleThreadExecutor();

    public EscPosPrinterBridge(Activity activity, WebView webView) {
        this.activity = activity;
        this.webView = webView;
        this.prefs = activity.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    public String getServerUrl() {
        String saved = prefs.getString(KEY_SERVER_URL, DEFAULT_SERVER_URL);
        if (saved == null || saved.isEmpty() || "https://pos.toserbaselamat.id".equals(saved)) {
            prefs.edit().putString(KEY_SERVER_URL, DEFAULT_SERVER_URL).apply();
            return DEFAULT_SERVER_URL;
        }
        return saved;
    }

    public String getPosPrinterSettingsJson() {
        try {
            JSONObject obj = new JSONObject();
            obj.put("autoPrint", prefs.getBoolean(KEY_AUTO_PRINT, true));
            obj.put("printMode", prefs.getString(KEY_PRINT_MODE, "TEXT"));
            obj.put("receiptType", prefs.getInt(KEY_RECEIPT_TYPE, 1));
            obj.put("columns", prefs.getInt(KEY_COLUMNS, 32));
            obj.put("feedLines", prefs.getInt(KEY_FEED_LINES, 4));
            obj.put("printerName", prefs.getString(KEY_BT_NAME, ""));
            return obj.toString();
        } catch (Exception e) {
            return "{\"autoPrint\":true,\"printMode\":\"TEXT\",\"receiptType\":1,\"columns\":32,\"feedLines\":4}";
        }
    }

    public void syncSettingsToWebView() {
        final String json = getPosPrinterSettingsJson();
        webView.post(() -> webView.evaluateJavascript(
            "try { localStorage.setItem('pos_printer_settings', JSON.stringify(" + json + ")); } catch(e) {}",
            null
        ));
    }

    @JavascriptInterface
    public boolean isAvailable() {
        return true;
    }

    @JavascriptInterface
    public boolean openCashDrawer() {
        executor.execute(() -> {
            try {
                ByteArrayOutputStream out = new ByteArrayOutputStream();
                // Standard ESC/POS kick drawer pin 2 & pin 5 for RJ11 compatibility
                out.write(new byte[]{0x1B, 0x40});
                out.write(new byte[]{0x1B, 0x70, 0x00, 0x19, (byte) 0xFA});
                out.write(new byte[]{0x1B, 0x70, 0x01, 0x19, (byte) 0xFA});
                sendBytes(out.toByteArray());
            } catch (Exception e) {
                showToast("Gagal buka laci RJ11: " + e.getMessage());
            }
        });
        return true;
    }

    @JavascriptInterface
    public boolean printRaw(String rawText) {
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
                if (!finalText.isEmpty()) {
                    out.write(finalText.getBytes(StandardCharsets.UTF_8));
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

    @JavascriptInterface
    public void openPrinterSettings() {
        activity.runOnUiThread(this::showSettingsDialog);
    }

    @SuppressLint("MissingPermission")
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

        // 2. Metode Koneksi Printer
        TextView modeLabel = new TextView(activity);
        modeLabel.setText("\nMetode Koneksi Printer (RJ11 Laci Kasir):");
        layout.addView(modeLabel);

        Spinner modeSpinner = new Spinner(activity);
        String[] modes = {"BLUETOOTH", "LAN", "USB"};
        modeSpinner.setAdapter(new ArrayAdapter<>(activity, android.R.layout.simple_spinner_dropdown_item, modes));
        String currentMode = prefs.getString(KEY_MODE, "BLUETOOTH");
        for (int i = 0; i < modes.length; i++) {
            if (modes[i].equals(currentMode)) modeSpinner.setSelection(i);
        }
        layout.addView(modeSpinner);

        // 3. Paired Bluetooth selector
        TextView btLabel = new TextView(activity);
        btLabel.setText("\nPilih Printer Bluetooth (Paired):");
        layout.addView(btLabel);

        List<String> btLabels = new ArrayList<>();
        List<String> btAddrs = new ArrayList<>();
        btLabels.add("-- Pilih Printer Bluetooth --");
        btAddrs.add("");

        BluetoothAdapter btAdapter = BluetoothAdapter.getDefaultAdapter();
        if (btAdapter != null) {
            try {
                Set<BluetoothDevice> paired = btAdapter.getBondedDevices();
                if (paired != null) {
                    for (BluetoothDevice dev : paired) {
                        btLabels.add((dev.getName() != null ? dev.getName() : "Printer") + " (" + dev.getAddress() + ")");
                        btAddrs.add(dev.getAddress());
                    }
                }
            } catch (SecurityException ignored) {
                btLabels.add("(Izin Bluetooth belum diberikan)");
                btAddrs.add("");
            }
        }

        Spinner btSpinner = new Spinner(activity);
        btSpinner.setAdapter(new ArrayAdapter<>(activity, android.R.layout.simple_spinner_dropdown_item, btLabels));
        String savedAddr = prefs.getString(KEY_BT_ADDR, "");
        for (int i = 0; i < btAddrs.size(); i++) {
            if (btAddrs.get(i).equals(savedAddr)) btSpinner.setSelection(i);
        }
        layout.addView(btSpinner);

        // 4. LAN IP & Port
        TextView lanLabel = new TextView(activity);
        lanLabel.setText("\nIP & Port Printer LAN/Wi-Fi (jika pakai LAN):");
        layout.addView(lanLabel);

        EditText ipInput = new EditText(activity);
        ipInput.setHint("Contoh: 192.168.1.200");
        ipInput.setText(prefs.getString(KEY_LAN_IP, ""));
        layout.addView(ipInput);

        EditText portInput = new EditText(activity);
        portInput.setHint("Port (default 9100)");
        portInput.setInputType(InputType.TYPE_CLASS_NUMBER);
        portInput.setText(String.valueOf(prefs.getInt(KEY_LAN_PORT, 9100)));
        layout.addView(portInput);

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
        colLabel.setText("\nLebar (Kolom, misal 32 atau 40):");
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

        new AlertDialog.Builder(activity)
            .setTitle("Pengaturan POS & Printer")
            .setView(scroll)
            .setPositiveButton("Simpan & Jalankan", (d, w) -> {
                String selMode = modes[modeSpinner.getSelectedItemPosition()];
                int btPos = btSpinner.getSelectedItemPosition();
                String selAddr = btPos >= 0 && btPos < btAddrs.size() ? btAddrs.get(btPos) : "";
                String selName = btPos >= 0 && btPos < btLabels.size() ? btLabels.get(btPos) : "";
                int port = parseIntSafe(portInput.getText().toString(), 9100);
                int cols = parseIntSafe(colInput.getText().toString(), 32);
                int feed = parseIntSafe(feedInput.getText().toString(), 4);
                String pMode = printModeValues[printModeSpinner.getSelectedItemPosition()];
                int rType = receiptTypeSpinner.getSelectedItemPosition() == 1 ? 2 : 1;
                boolean autoP = autoPrintCheck.isChecked();

                String newUrl = normalizeUrl(urlInput.getText().toString().trim());
                boolean urlChanged = !newUrl.equals(getServerUrl());

                prefs.edit()
                    .putString(KEY_MODE, selMode)
                    .putString(KEY_BT_ADDR, selAddr)
                    .putString(KEY_BT_NAME, selName)
                    .putString(KEY_LAN_IP, ipInput.getText().toString().trim())
                    .putInt(KEY_LAN_PORT, port)
                    .putString(KEY_SERVER_URL, newUrl)
                    .putString(KEY_PRINT_MODE, pMode)
                    .putInt(KEY_RECEIPT_TYPE, rType)
                    .putInt(KEY_COLUMNS, cols)
                    .putInt(KEY_FEED_LINES, feed)
                    .putBoolean(KEY_AUTO_PRINT, autoP)
                    .apply();

                syncSettingsToWebView();
                showToast("Pengaturan tersimpan (" + selMode + ")");
                String currentWebUrl = webView.getUrl();
                if (urlChanged || currentWebUrl == null || currentWebUrl.startsWith("about:") || currentWebUrl.startsWith("data:")) {
                    String finalUrl = newUrl;
                    webView.post(() -> webView.loadUrl(finalUrl));
                }
            })
            .setNeutralButton("Test Print & Laci", (d, w) -> {
                String selMode = modes[modeSpinner.getSelectedItemPosition()];
                int btPos = btSpinner.getSelectedItemPosition();
                String selAddr = btPos >= 0 && btPos < btAddrs.size() ? btAddrs.get(btPos) : "";
                int port = parseIntSafe(portInput.getText().toString(), 9100);

                prefs.edit()
                    .putString(KEY_MODE, selMode)
                    .putString(KEY_BT_ADDR, selAddr)
                    .putString(KEY_LAN_IP, ipInput.getText().toString().trim())
                    .putInt(KEY_LAN_PORT, port)
                    .apply();

                openCashDrawer();
                printRaw("TEST PRINTER SM POS KASIR\nLaci RJ11 & Cetak Struk OK\n--------------------------------\n");
            })
            .setNegativeButton("Tutup", null)
            .show();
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
        String addr = prefs.getString(KEY_BT_ADDR, "");
        if (addr.isEmpty()) {
            throw new IllegalStateException("Printer Bluetooth belum dipilih di Pengaturan Printer.");
        }
        BluetoothAdapter adapter = BluetoothAdapter.getDefaultAdapter();
        if (adapter == null || !adapter.isEnabled()) {
            throw new IllegalStateException("Bluetooth perangkat belum aktif.");
        }
        BluetoothDevice device = adapter.getRemoteDevice(addr);
        try (BluetoothSocket socket = device.createRfcommSocketToServiceRecord(SPP_UUID)) {
            socket.connect();
            OutputStream os = socket.getOutputStream();
            os.write(data);
            os.flush();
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
        }
    }

    private void sendViaUsb(byte[] data) throws Exception {
        UsbManager usbManager = (UsbManager) activity.getSystemService(Context.USB_SERVICE);
        if (usbManager == null || usbManager.getDeviceList().isEmpty()) {
            throw new IllegalStateException("Tidak ada printer USB OTG yang terdeteksi.");
        }

        UsbDevice target = null;
        UsbInterface targetIntf = null;
        UsbEndpoint targetEp = null;

        for (UsbDevice dev : usbManager.getDeviceList().values()) {
            for (int i = 0; i < dev.getInterfaceCount(); i++) {
                UsbInterface intf = dev.getInterface(i);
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

        if (target == null) {
            throw new IllegalStateException("Endpoint printer USB tidak ditemukan.");
        }

        if (!usbManager.hasPermission(target)) {
            int flags = Build.VERSION.SDK_INT >= Build.VERSION_CODES.M ? PendingIntent.FLAG_IMMUTABLE : 0;
            PendingIntent pi = PendingIntent.getBroadcast(activity, 0, new Intent(ACTION_USB_PERMISSION), flags);
            usbManager.requestPermission(target, pi);
            throw new IllegalStateException("Silakan izinkan akses USB printer lalu coba ulang.");
        }

        UsbDeviceConnection conn = usbManager.openDevice(target);
        if (conn == null) {
            throw new IllegalStateException("Gagal membuka koneksi USB printer.");
        }
        try {
            conn.claimInterface(targetIntf, true);
            conn.bulkTransfer(targetEp, data, data.length, 4000);
        } finally {
            conn.releaseInterface(targetIntf);
            conn.close();
        }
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
