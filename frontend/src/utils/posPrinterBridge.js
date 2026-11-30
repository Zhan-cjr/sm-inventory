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
