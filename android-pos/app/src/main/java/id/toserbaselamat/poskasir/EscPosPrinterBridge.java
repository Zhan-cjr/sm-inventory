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
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.Spinner;
import android.widget.TextView;
import android.widget.Toast;

import androidx.appcompat.app.AlertDialog;

import java.io.ByteArrayOutputStream;
import java.io.OutputStream;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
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
    private static final String DEFAULT_SERVER_URL = "https://pos.toserbaselamat.id";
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
        return prefs.getString(KEY_SERVER_URL, DEFAULT_SERVER_URL);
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
                ByteArrayOutputStream out = new ByteArrayOutputStream();
                out.write(new byte[]{0x1B, 0x40}); // ESC @ Init
                if (rawText != null && !rawText.isEmpty()) {
                    out.write(rawText.getBytes(StandardCharsets.UTF_8));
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

        TextView modeLabel = new TextView(activity);
        modeLabel.setText("Metode Koneksi Printer (RJ11 Laci Kasir):");
        layout.addView(modeLabel);

        Spinner modeSpinner = new Spinner(activity);
        String[] modes = {"BLUETOOTH", "LAN", "USB"};
        modeSpinner.setAdapter(new ArrayAdapter<>(activity, android.R.layout.simple_spinner_dropdown_item, modes));
        String currentMode = prefs.getString(KEY_MODE, "BLUETOOTH");
        for (int i = 0; i < modes.length; i++) {
            if (modes[i].equals(currentMode)) modeSpinner.setSelection(i);
        }
        layout.addView(modeSpinner);

        // Paired Bluetooth selector
        TextView btLabel = new TextView(activity);
        btLabel.setText("\nPrinter Bluetooth Terpasang (Paired):");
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

        // LAN IP & Port
        TextView lanLabel = new TextView(activity);
        lanLabel.setText("\nIP Printer LAN/Wi-Fi (Port 9100):");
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

        // Server URL
        TextView urlLabel = new TextView(activity);
        urlLabel.setText("\nURL Server POS:");
        layout.addView(urlLabel);

        EditText urlInput = new EditText(activity);
        urlInput.setText(getServerUrl());
        layout.addView(urlInput);

        ScrollView scroll = new ScrollView(activity);
        scroll.addView(layout);

        new AlertDialog.Builder(activity)
            .setTitle("Settings URL & Printer RJ11")
            .setView(scroll)
            .setPositiveButton("Simpan", (d, w) -> {
                String selMode = modes[modeSpinner.getSelectedItemPosition()];
                int btPos = btSpinner.getSelectedItemPosition();
                String selAddr = btPos >= 0 && btPos < btAddrs.size() ? btAddrs.get(btPos) : "";
                String selName = btPos >= 0 && btPos < btLabels.size() ? btLabels.get(btPos) : "";
                int port = 9100;
                try {
                    port = Integer.parseInt(portInput.getText().toString().trim());
                } catch (NumberFormatException ignored) {}

                String newUrl = normalizeUrl(urlInput.getText().toString().trim());
                boolean urlChanged = !newUrl.equals(getServerUrl());

                prefs.edit()
                    .putString(KEY_MODE, selMode)
                    .putString(KEY_BT_ADDR, selAddr)
                    .putString(KEY_BT_NAME, selName)
                    .putString(KEY_LAN_IP, ipInput.getText().toString().trim())
                    .putInt(KEY_LAN_PORT, port)
                    .putString(KEY_SERVER_URL, newUrl)
                    .apply();

                showToast("Pengaturan tersimpan (" + selMode + ")");
                String currentWebUrl = webView.getUrl();
                if (urlChanged || currentWebUrl == null || currentWebUrl.startsWith("about:") || currentWebUrl.startsWith("data:")) {
                    String finalUrl = newUrl;
                    webView.post(() -> webView.loadUrl(finalUrl));
                }
            })
            .setNeutralButton("Test Print & Buka Laci", (d, w) -> {
                String selMode = modes[modeSpinner.getSelectedItemPosition()];
                int btPos = btSpinner.getSelectedItemPosition();
                String selAddr = btPos >= 0 && btPos < btAddrs.size() ? btAddrs.get(btPos) : "";
                int port = 9100;
                try {
                    port = Integer.parseInt(portInput.getText().toString().trim());
                } catch (NumberFormatException ignored) {}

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
            throw new IllegalStateException("Bluetooth tablet belum aktif.");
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
