/**
 * Unified native printer & RJ11 cash drawer bridge across:
 * 1. Desktop POS (Electron: window.electronAPI)
 * 2. Android APK POS (WebView JavascriptInterface: window.androidPOS)
 */

export const isAndroidPosApp = () => {
  return typeof window !== 'undefined' && Boolean(window.androidPOS);
};

export const hasNativePrinterBridge = () => {
  return typeof window !== 'undefined' && Boolean(window.electronAPI || window.androidPOS);
};

export const openNativeCashDrawer = async (printerName = 'LPT1') => {
  if (typeof window === 'undefined') return false;

  if (window.electronAPI?.openCashDrawer) {
    return window.electronAPI.openCashDrawer(printerName);
  }

  if (window.androidPOS?.openCashDrawer) {
    return Boolean(window.androidPOS.openCashDrawer());
  }

  return false;
};

export const printNativeRawText = async (rawText, printerName = 'LPT1') => {
  if (typeof window === 'undefined') return false;

  if (window.electronAPI?.printRaw) {
    return window.electronAPI.printRaw(rawText, printerName);
  }

  if (window.androidPOS?.printRaw) {
    return Boolean(window.androidPOS.printRaw(String(rawText ?? '')));
  }

  return false;
};

export const openNativePrinterSettings = () => {
  if (typeof window !== 'undefined' && window.androidPOS?.openPrinterSettings) {
    window.androidPOS.openPrinterSettings();
    return true;
  }
  return false;
};

export const getDetectedNativePrinters = async () => {
  if (typeof window === 'undefined') return [];

  if (window.electronAPI?.getPrinters) {
    try {
      const list = await window.electronAPI.getPrinters();
      if (Array.isArray(list)) {
        return list.map(p => ({
          id: p.name,
          name: p.displayName || p.name,
          mode: 'DESKTOP',
          selected: Boolean(p.isDefault)
        }));
      }
    } catch (e) {
      console.error('Failed to fetch Electron printers:', e);
    }
  }

  if (window.androidPOS?.getDetectedPrintersJson) {
    try {
      const raw = window.androidPOS.getDetectedPrintersJson();
      const parsed = JSON.parse(raw || '[]');
      if (Array.isArray(parsed)) {
        return parsed;
      }
    } catch (e) {
      console.error('Failed to fetch Android detected printers:', e);
    }
  }

  return [];
};

export const selectNativePrinter = (printerId) => {
  if (typeof window !== 'undefined' && window.androidPOS?.selectPrinter) {
    return Boolean(window.androidPOS.selectPrinter(String(printerId ?? '')));
  }
  return false;
};

export const testNativePrinterAndDrawer = async (printerName = '') => {
  if (typeof window === 'undefined') return false;
  if (window.androidPOS?.testPrintAndDrawer) {
    window.androidPOS.testPrintAndDrawer();
    return true;
  }
  await openNativeCashDrawer(printerName || 'LPT1');
  await printNativeRawText(
    'TEST PRINTER SM POS KASIR\nLaci RJ11 & Cetak Struk OK\n--------------------------------\n',
    printerName
  );
  return true;
};
