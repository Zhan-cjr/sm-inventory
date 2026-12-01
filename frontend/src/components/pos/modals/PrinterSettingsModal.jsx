import React, { useState, useEffect } from 'react';
import { Printer, RefreshCw, Settings, X } from 'lucide-react';
import {
  getDetectedNativePrinters,
  hasNativePrinterBridge,
  isAndroidPosApp,
  openNativePrinterSettings,
  selectNativePrinter,
  testNativePrinterAndDrawer
} from '../../../utils/posPrinterBridge';

export const PrinterSettingsModal = ({
  isOpen,
  onClose,
  localPrinterSettings,
  setLocalPrinterSettings
}) => {
  const [detectedPrinters, setDetectedPrinters] = useState([]);
  const [isLoadingPrinters, setIsLoadingPrinters] = useState(false);

  const loadPrinters = async () => {
    setIsLoadingPrinters(true);
    try {
      const list = await getDetectedNativePrinters();
      setDetectedPrinters(list);
      if (list.length > 0) {
        const active = list.find(p => p.selected) || list[0];
        if (active && !localPrinterSettings.printerName) {
          setLocalPrinterSettings(p => ({
            ...p,
            printerName: active.name,
            printerId: active.id
          }));
        }
      }
    } finally {
      setIsLoadingPrinters(false);
    }
  };

  useEffect(() => {
    if (isOpen) {
      loadPrinters();
    }
  }, [isOpen]);

  if (!isOpen) return null;

  const handleCancel = () => {
    try {
      const saved = JSON.parse(localStorage.getItem('pos_printer_settings')) || { autoPrint: false, printMode: 'TEXT', receiptType: 1 };
      setLocalPrinterSettings(saved);
    } catch (e) {
      // ignore
    }
    onClose();
  };

  const handleSave = () => {
    if (isAndroidPosApp() && localPrinterSettings.printerId) {
      selectNativePrinter(localPrinterSettings.printerId);
    }
    localStorage.setItem('pos_printer_settings', JSON.stringify(localPrinterSettings));
    onClose();
  };

  return (
    <div className="change-modal-overlay">
      <div className="change-modal-content settings-card fade-in" style={{ maxWidth: '480px', maxHeight: '90vh', overflowY: 'auto' }}>
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '1.25rem' }}>
          <h2 style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', margin: 0, fontSize: '1.25rem' }}>
            <Printer size={24} className="text-primary" /> Pengaturan Printer Lokal
          </h2>
          <button onClick={onClose} style={{ background: 'transparent', border: 'none', cursor: 'pointer', color: '#64748b' }}>
            <X size={24} />
          </button>
        </div>

        <div style={{ marginBottom: '1.25rem', textAlign: 'left' }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.5rem' }}>
            <label style={{ fontWeight: 'bold', color: '#334155', margin: 0 }}>
              Pilih Printer Terdeteksi
            </label>
            <button
              type="button"
              onClick={loadPrinters}
              disabled={isLoadingPrinters}
              style={{
                display: 'inline-flex',
                alignItems: 'center',
                gap: '4px',
                background: '#f1f5f9',
                border: '1px solid #cbd5e1',
                borderRadius: '6px',
                padding: '4px 8px',
                fontSize: '0.78rem',
                cursor: 'pointer',
                color: '#334155'
              }}
            >
              <RefreshCw size={13} /> {isLoadingPrinters ? 'Memuat...' : 'Refresh'}
            </button>
          </div>

          {detectedPrinters.length > 0 ? (
            <select
              className="modern-barcode-input"
              value={
                isAndroidPosApp()
                  ? (localPrinterSettings.printerId || detectedPrinters.find(p => p.name === localPrinterSettings.printerName)?.id || detectedPrinters[0]?.id || '')
                  : (localPrinterSettings.printerName || '')
              }
              onChange={(e) => {
                const val = e.target.value;
                if (isAndroidPosApp()) {
                  const found = detectedPrinters.find(p => p.id === val);
                  if (found) {
                    selectNativePrinter(found.id);
                    setLocalPrinterSettings(p => ({
                      ...p,
                      printerId: found.id,
                      printerName: found.name
                    }));
                  }
                } else {
                  setLocalPrinterSettings(p => ({ ...p, printerName: val }));
                }
              }}
              style={{ width: '100%', padding: '0.6rem', marginBottom: '0.75rem', background: '#fff' }}
            >
              {!isAndroidPosApp() && <option value="">-- Default Printer Sistem --</option>}
              {detectedPrinters.map((p) => (
                <option key={p.id} value={isAndroidPosApp() ? p.id : p.name}>
                  {p.name}
                </option>
              ))}
            </select>
          ) : (
            <input
              type="text"
              className="modern-barcode-input"
              placeholder="Nama Printer Target (Kosongkan untuk default)"
              value={localPrinterSettings.printerName || ''}
              onChange={(e) => setLocalPrinterSettings(p => ({ ...p, printerName: e.target.value }))}
              style={{ width: '100%', padding: '0.5rem', marginBottom: '0.75rem' }}
            />
          )}

          {hasNativePrinterBridge() && (
            <div style={{ display: 'flex', gap: '8px', marginBottom: '1.25rem', flexWrap: 'wrap' }}>
              <button
                type="button"
                className="btn-secondary"
                onClick={() => testNativePrinterAndDrawer(localPrinterSettings.printerName)}
                style={{ flex: 1, padding: '0.5rem 0.75rem', fontSize: '0.82rem', display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '6px' }}
              >
                <Printer size={15} /> Test Print & Buka Laci
              </button>
              {isAndroidPosApp() && (
                <button
                  type="button"
                  className="btn-secondary"
                  onClick={() => openNativePrinterSettings()}
                  style={{ flex: 1, padding: '0.5rem 0.75rem', fontSize: '0.82rem', display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '6px' }}
                >
                  <Settings size={15} /> Scan USB / BT / LAN
                </button>
              )}
            </div>
          )}

          <label style={{ display: 'block', fontWeight: 'bold', marginBottom: '0.5rem', color: '#334155' }}>Mode Tampilan Cetak</label>
          <div style={{ display: 'flex', gap: '1rem', marginBottom: '1.25rem' }}>
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', cursor: 'pointer', padding: '0.5rem', border: '1px solid #cbd5e1', borderRadius: '6px', flex: 1 }}>
              <input type="radio" name="autoPrint" checked={!localPrinterSettings.autoPrint} onChange={() => setLocalPrinterSettings(p => ({ ...p, autoPrint: false }))} />
              Preview Dahulu
            </label>
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', cursor: 'pointer', padding: '0.5rem', border: '1px solid #cbd5e1', borderRadius: '6px', flex: 1 }}>
              <input type="radio" name="autoPrint" checked={localPrinterSettings.autoPrint} onChange={() => setLocalPrinterSettings(p => ({ ...p, autoPrint: true }))} />
              Cetak Langsung
            </label>
          </div>

          <label style={{ display: 'block', fontWeight: 'bold', marginBottom: '0.5rem', color: '#334155' }}>Kualitas / Driver Cetak</label>
          <div style={{ display: 'flex', flexDirection: 'column', gap: '0.5rem' }}>
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', cursor: 'pointer', padding: '0.5rem', border: '1px solid #cbd5e1', borderRadius: '6px' }} title="Pilih ini jika menggunakan driver TM-U220 standar (Lambat tapi rapi)">
              <input type="radio" name="printMode" checked={localPrinterSettings.printMode === 'GRAPHIC'} onChange={() => setLocalPrinterSettings(p => ({ ...p, printMode: 'GRAPHIC' }))} />
              <span>
                <strong>Grafis (Driver Bawaan)</strong>
                <span style={{ display: 'block', fontSize: '0.8rem', color: '#64748b' }}>Cetak presisi, butuh setting auto-cut manual di printer.</span>
              </span>
            </label>
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', cursor: 'pointer', padding: '0.5rem', border: '1px solid #cbd5e1', borderRadius: '6px' }} title="Pilih ini jika menggunakan driver Generic / Text Only (Cepat & Buka laci)">
              <input type="radio" name="printMode" checked={localPrinterSettings.printMode === 'TEXT'} onChange={() => setLocalPrinterSettings(p => ({ ...p, printMode: 'TEXT' }))} />
              <span>
                <strong>Text Only (ESC/POS)</strong>
                <span style={{ display: 'block', fontSize: '0.8rem', color: '#64748b' }}>Sangat cepat, otomatis buka laci RJ11.</span>
              </span>
            </label>
          </div>

          <label style={{ display: 'block', fontWeight: 'bold', marginBottom: '0.5rem', marginTop: '1.25rem', color: '#334155' }}>Format Struk</label>
          <div style={{ display: 'flex', gap: '1rem', marginBottom: '1.25rem' }}>
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', cursor: 'pointer', padding: '0.5rem', border: '1px solid #cbd5e1', borderRadius: '6px', flex: 1 }}>
              <input type="radio" name="receiptType" checked={localPrinterSettings.receiptType !== 2} onChange={() => setLocalPrinterSettings(p => ({ ...p, receiptType: 1 }))} />
              Standar (Header di Atas)
            </label>
            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', cursor: 'pointer', padding: '0.5rem', border: '1px solid #cbd5e1', borderRadius: '6px', flex: 1 }}>
              <input type="radio" name="receiptType" checked={localPrinterSettings.receiptType === 2} onChange={() => setLocalPrinterSettings(p => ({ ...p, receiptType: 2 }))} />
              Hemat (Header di Bawah)
            </label>
          </div>

          <div style={{ display: 'flex', gap: '1rem', marginBottom: '0.75rem' }}>
            <div style={{ flex: 1 }}>
              <label style={{ display: 'block', fontWeight: 'bold', marginBottom: '0.5rem', color: '#334155' }}>Banyak Huruf (Kolom)</label>
              <input
                type="number"
                className="modern-barcode-input"
                value={localPrinterSettings.columns || 32}
                onChange={(e) => setLocalPrinterSettings(p => ({ ...p, columns: parseInt(e.target.value, 10) || 32 }))}
                style={{ width: '100%', padding: '0.5rem' }}
              />
              <small style={{ color: '#64748b', fontSize: '0.75rem' }}>32 (58mm) atau 40 (76mm/80mm)</small>
            </div>
            <div style={{ flex: 1 }}>
              <label style={{ display: 'block', fontWeight: 'bold', marginBottom: '0.5rem', color: '#334155' }}>Tambahkan Feed</label>
              <input
                type="number"
                className="modern-barcode-input"
                value={localPrinterSettings.feedLines ?? 4}
                onChange={(e) => setLocalPrinterSettings(p => ({ ...p, feedLines: parseInt(e.target.value, 10) || 0 }))}
                style={{ width: '100%', padding: '0.5rem' }}
              />
              <small style={{ color: '#64748b', fontSize: '0.75rem' }}>Baris kosong di bawah struk</small>
            </div>
          </div>
        </div>

        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '10px' }}>
          <button className="btn-secondary" onClick={handleCancel}>Batal</button>
          <button className="btn-primary" onClick={handleSave}>Simpan</button>
        </div>
      </div>
    </div>
  );
};
