import React, { useState, useEffect, useMemo, useRef } from 'react';
import {
  PackageCheck,
  RefreshCw,
  Search,
  Wifi,
  WifiOff,
  Camera,
  X,
  Plus,
  Minus,
  CheckCircle2,
  AlertTriangle,
  ArrowLeft,
  Save
} from 'lucide-react';
import { Html5QrcodeScanner } from 'html5-qrcode';

const SYNC_CACHE_PREFIX = 'wh_pwa_sync_cache_';
const DRAFT_PREFIX = 'wh_pwa_draft_';

const getSyncCacheKey = (branchId) => `${SYNC_CACHE_PREFIX}${branchId || 'all'}`;
const getDraftKey = (poId) => `${DRAFT_PREFIX}${poId}`;

export function MobileWarehouseCheck({ user, authToken }) {
  const [isOnline, setIsOnline] = useState(() => navigator.onLine);
  const [selectedBranchId, setSelectedBranchId] = useState(() => user?.branch_id || '');
  const [syncData, setSyncData] = useState(() => {
    try {
      const raw = localStorage.getItem(getSyncCacheKey(user?.branch_id || 'all'));
      return raw ? JSON.parse(raw) : null;
    } catch {
      return null;
    }
  });
  const [isSyncing, setIsSyncing] = useState(false);
  const [alert, setAlert] = useState(null);

  // Selection state
  const [supplierSearch, setSupplierSearch] = useState('');
  const [selectedSupplierId, setSelectedSupplierId] = useState('');
  const [autoLastPo, setAutoLastPo] = useState(false);
  const [selectedPoId, setSelectedPoId] = useState('');

  // Active scan state
  const [activePo, setActivePo] = useState(null);
  const [scannedQtys, setScannedQtys] = useState({});
  const [notes, setNotes] = useState('');
  const [barcodeInput, setBarcodeInput] = useState('');
  const [itemSearch, setItemSearch] = useState('');
  const [isCameraOpen, setIsCameraOpen] = useState(false);
  const [lastScanMethod, setLastScanMethod] = useState('manual');
  const [isSubmitting, setIsSubmitting] = useState(false);

  const barcodeInputRef = useRef(null);
  const qtyInputRefs = useRef({});
  const scannerRef = useRef(null);
  const audioCtxRef = useRef(null);

  const playSound = (type) => {
    try {
      const AudioCtx = window.AudioContext || window.webkitAudioContext;
      if (!AudioCtx) return;
      if (!audioCtxRef.current) {
        audioCtxRef.current = new AudioCtx();
      }
      const ctx = audioCtxRef.current;
      if (ctx.state === 'suspended') {
        ctx.resume().catch(() => {});
      }

      const playTone = (freq, startOffset, duration, wave = 'sine', gainVal = 0.22) => {
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = wave;
        osc.frequency.setValueAtTime(freq, ctx.currentTime + startOffset);
        gain.gain.setValueAtTime(gainVal, ctx.currentTime + startOffset);
        gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + startOffset + duration);
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start(ctx.currentTime + startOffset);
        osc.stop(ctx.currentTime + startOffset + duration);
      };

      if (type === 'success') {
        playTone(880, 0, 0.08, 'sine', 0.22);
        playTone(1320, 0.09, 0.11, 'sine', 0.24);
      } else if (type === 'warning') {
        playTone(620, 0, 0.12, 'triangle', 0.28);
        playTone(420, 0.13, 0.14, 'triangle', 0.28);
        playTone(620, 0.28, 0.14, 'triangle', 0.28);
        if (navigator.vibrate) navigator.vibrate([100, 50, 100]);
      } else if (type === 'error') {
        playTone(220, 0, 0.22, 'sawtooth', 0.2);
        if (navigator.vibrate) navigator.vibrate([200]);
      }
    } catch {
      // Ignore audio errors on restricted devices
    }
  };

  useEffect(() => {
    const onOnline = () => setIsOnline(true);
    const onOffline = () => setIsOnline(false);
    window.addEventListener('online', onOnline);
    window.addEventListener('offline', onOffline);
    return () => {
      window.removeEventListener('online', onOnline);
      window.removeEventListener('offline', onOffline);
    };
  }, []);

  // Load cached data when branch changes
  useEffect(() => {
    const key = getSyncCacheKey(user?.branch_id || selectedBranchId || 'all');
    try {
      const raw = localStorage.getItem(key);
      setSyncData(raw ? JSON.parse(raw) : null);
    } catch {
      setSyncData(null);
    }
  }, [selectedBranchId, user?.branch_id]);

  const handleSync = async (silent = false) => {
    if (!navigator.onLine) {
      if (!silent) {
        setAlert({ type: 'warning', text: 'Sedang offline. Gunakan data yang sudah dimuat sebelumnya.' });
      }
      return;
    }
    setIsSyncing(true);
    if (!silent) setAlert(null);
    try {
      const branchParam = user?.branch_id || selectedBranchId;
      const url = branchParam
        ? `/api/v1/warehouse-checks/sync-data?branch_id=${encodeURIComponent(branchParam)}`
        : '/api/v1/warehouse-checks/sync-data';

      const res = await fetch(url, {
        headers: {
          Accept: 'application/json',
          Authorization: `Bearer ${authToken}`,
        },
      });
      const json = await res.json();
      if (!res.ok || !json.success) {
        throw new Error(json.message || 'Gagal memuat data pengecekan gudang.');
      }

      const payload = {
        syncedAt: json.synced_at || new Date().toISOString(),
        branches: json.data?.branches || [],
        suppliers: json.data?.suppliers || [],
        purchaseOrders: json.data?.purchase_orders || [],
        recentChecks: json.data?.recent_checks || [],
      };
      localStorage.setItem(getSyncCacheKey(branchParam || 'all'), JSON.stringify(payload));
      setSyncData(payload);
      if (!silent) {
        setAlert({ type: 'success', text: `Sinkron berhasil: ${payload.purchaseOrders.length} PO aktif siap dicek (bisa offline).` });
      }
    } catch (err) {
      if (!silent) {
        setAlert({ type: 'error', text: err.message || 'Gagal sinkronisasi data.' });
      }
    } finally {
      setIsSyncing(false);
    }
  };

  // Auto-sync on mount if online
  useEffect(() => {
    if (navigator.onLine && authToken) {
      handleSync(true);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selectedBranchId]);

  // Camera scanner lifecycle
  useEffect(() => {
    if (!isCameraOpen) {
      if (scannerRef.current) {
        scannerRef.current.clear().catch(() => {});
        scannerRef.current = null;
      }
      return;
    }

    const timer = setTimeout(() => {
      try {
        const scanner = new Html5QrcodeScanner(
          'wh-camera-reader',
          { fps: 10, qrbox: { width: 240, height: 140 }, rememberLastUsedCamera: true },
          false
        );
        scanner.render(
          (decodedText) => {
            setIsCameraOpen(false);
            processBarcode(decodedText, 'camera');
          },
          () => {}
        );
        scannerRef.current = scanner;
      } catch (e) {
        setAlert({ type: 'error', text: 'Gagal membuka kamera: ' + (e.message || e) });
        setIsCameraOpen(false);
      }
    }, 150);

    return () => {
      clearTimeout(timer);
      if (scannerRef.current) {
        scannerRef.current.clear().catch(() => {});
        scannerRef.current = null;
      }
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isCameraOpen, activePo]);

  const suppliers = syncData?.suppliers || [];
  const purchaseOrders = syncData?.purchaseOrders || [];
  const branches = syncData?.branches || [];
  const recentChecks = syncData?.recentChecks || [];

  const filteredSuppliers = useMemo(() => {
    const q = supplierSearch.trim().toLowerCase();
    if (!q) return suppliers;
    return suppliers.filter((s) => String(s.name || '').toLowerCase().includes(q));
  }, [suppliers, supplierSearch]);

  const filteredPOs = useMemo(() => {
    if (!selectedSupplierId) return [];
    return purchaseOrders.filter((po) => String(po.supplier_id) === String(selectedSupplierId));
  }, [purchaseOrders, selectedSupplierId]);

  // Auto-select supplier if search narrows to 1
  useEffect(() => {
    if (supplierSearch.trim() && filteredSuppliers.length === 1) {
      setSelectedSupplierId(String(filteredSuppliers[0].id));
    }
  }, [supplierSearch, filteredSuppliers]);

  // Auto-select PO when supplier has 1 PO or autoLastPo is checked
  useEffect(() => {
    if (!selectedSupplierId || filteredPOs.length === 0) {
      setSelectedPoId('');
      return;
    }
    if (filteredPOs.length === 1 || autoLastPo) {
      setSelectedPoId(String(filteredPOs[0].id));
    } else if (!filteredPOs.some((p) => String(p.id) === String(selectedPoId))) {
      setSelectedPoId('');
    }
  }, [selectedSupplierId, filteredPOs, autoLastPo, selectedPoId]);

  const saveLocalDraft = (poId, qtys, noteText) => {
    try {
      localStorage.setItem(
        getDraftKey(poId),
        JSON.stringify({ qtys, notes: noteText, updatedAt: new Date().toISOString() })
      );
    } catch (e) {
      console.warn('Failed to save warehouse draft:', e);
    }
  };

  const openPoForScan = (po) => {
    if (!po) return;
    const initialQtys = {};
    (po.items || []).forEach((it) => {
      const q = Number(it.qty_scanned || 0);
      if (q > 0) {
        initialQtys[it.product_id] = q;
      }
    });
    let initialNotes = po.target_check_notes || '';

    try {
      const rawDraft = localStorage.getItem(getDraftKey(po.id));
      if (rawDraft) {
        const parsed = JSON.parse(rawDraft);
        if (parsed?.qtys) {
          Object.keys(parsed.qtys).forEach((pid) => {
            const q = Number(parsed.qtys[pid] || 0);
            if (q > 0) {
              initialQtys[pid] = q;
            }
          });
        }
        if (typeof parsed?.notes === 'string') {
          initialNotes = parsed.notes;
        }
      }
    } catch {}

    setScannedQtys(initialQtys);
    setNotes(initialNotes);
    setItemSearch('');
    setBarcodeInput('');
    setLastScanMethod('manual');
    setAlert(null);
    setActivePo(po);
    setTimeout(() => barcodeInputRef.current?.focus(), 150);
  };

  const updateItemQty = (productId, nextQty, playWarningOnOver = true) => {
    const prevQty = Number(scannedQtys[productId] || 0);
    const val = nextQty === '' ? '' : Math.max(0, Number(nextQty) || 0);
    if (playWarningOnOver && val !== '' && activePo) {
      const matchedItem = (activePo.items || []).find((it) => it.product_id === productId);
      const poQty = Number(matchedItem?.qty_po || 0);
      if (val > poQty && prevQty <= poQty) {
        playSound('warning');
      }
    }
    setScannedQtys((prev) => {
      const updated = { ...prev, [productId]: val };
      if (activePo) saveLocalDraft(activePo.id, updated, notes);
      return updated;
    });
  };

  const removeScannedItem = (productId) => {
    setScannedQtys((prev) => {
      const updated = { ...prev };
      delete updated[productId];
      if (activePo) saveLocalDraft(activePo.id, updated, notes);
      return updated;
    });
  };

  const handleQtyEnter = (productId) => {
    if (scannedQtys[productId] === '' || scannedQtys[productId] === undefined) {
      updateItemQty(productId, 0);
    }
    const activeEl = qtyInputRefs.current[productId];
    if (activeEl) {
      activeEl.blur();
    }
    if (lastScanMethod === 'camera') {
      setIsCameraOpen(true);
    } else {
      setTimeout(() => {
        barcodeInputRef.current?.focus();
        barcodeInputRef.current?.select();
      }, 100);
    }
  };

  const processBarcode = (rawCode, method = 'manual') => {
    if (!activePo) return;
    const code = String(rawCode || '').trim().toLowerCase();
    if (!code) return;

    setLastScanMethod(method);

    const matched = (activePo.items || []).find((it) => {
      if (String(it.barcode || '').trim().toLowerCase() === code) return true;
      if (String(it.sku || '').trim().toLowerCase() === code) return true;
      if (Array.isArray(it.additional_barcodes)) {
        return it.additional_barcodes.some((b) => String(b).trim().toLowerCase() === code);
      }
      return false;
    });

    if (!matched) {
      playSound('error');
      setAlert({ type: 'error', text: `Barcode/SKU "${rawCode}" tidak ada di PO ${activePo.po_number}.` });
      return;
    }

    const alreadyInList = Object.prototype.hasOwnProperty.call(scannedQtys, matched.product_id);
    const currentQty = Number(scannedQtys[matched.product_id] || 0);
    const defaultQty = Number(matched.qty_po) > 0 ? Number(matched.qty_po) : 1;
    const nextQty = (!alreadyInList || currentQty <= 0) ? defaultQty : currentQty + 1;
    const isOverPo = nextQty > Number(matched.qty_po || 0);

    updateItemQty(matched.product_id, nextQty, false);
    playSound(isOverPo ? 'warning' : 'success');
    setAlert({
      type: isOverPo ? 'warning' : 'success',
      text: isOverPo
        ? `⚠️ ${matched.name} — Qty (${nextQty}) melebihi Sisa PO (${matched.qty_po})!`
        : `${matched.name} — Qty: ${nextQty} (Sisa PO: ${matched.qty_po})`,
    });

    setTimeout(() => {
      const input = qtyInputRefs.current[matched.product_id];
      if (input) {
        input.focus();
        input.select();
      }
    }, method === 'camera' ? 220 : 80);
  };

  const handleSubmit = async () => {
    if (!activePo) return;

    if (!navigator.onLine) {
      setAlert({
        type: 'warning',
        text: 'Anda sedang OFFLINE. Simpan wajib online — draft sudah aman di HP, silakan ke area bersinyal lalu klik Simpan lagi.',
      });
      return;
    }

    const cleanScanned = {};
    Object.entries(scannedQtys).forEach(([pid, q]) => {
      const num = Number(q || 0);
      if (num > 0) cleanScanned[pid] = num;
    });

    if (Object.keys(cleanScanned).length === 0) {
      setAlert({ type: 'error', text: 'Belum ada barang yang di-scan (qty > 0).' });
      return;
    }

    setIsSubmitting(true);
    setAlert(null);
    try {
      const res = await fetch(`/api/v1/warehouse-checks/submit/${activePo.id}`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          Authorization: `Bearer ${authToken}`,
        },
        body: JSON.stringify({
          scanned_items: cleanScanned,
          check_id: activePo.target_check_id || null,
          notes,
        }),
      });
      const json = await res.json();
      if (!res.ok || !json.success) {
        throw new Error(json.message || 'Gagal menyimpan pengecekan gudang.');
      }

      localStorage.removeItem(getDraftKey(activePo.id));
      setActivePo(null);
      setAlert({
        type: json.status_type === 'warning' ? 'warning' : 'success',
        text: json.message,
      });
      handleSync(true);
    } catch (err) {
      setAlert({
        type: 'error',
        text: (err.message || 'Gagal mengirim ke server.') + ' Draft tetap tersimpan aman di HP.',
      });
    } finally {
      setIsSubmitting(false);
    }
  };

  const hasLocalDraft = (poId) => {
    try {
      return Boolean(localStorage.getItem(getDraftKey(poId)));
    } catch {
      return false;
    }
  };

  // RENDER: ACTIVE SCAN SCREEN
  if (activePo) {
    const items = activePo.items || [];
    const scannedItemsOnly = items.filter((it) => Object.prototype.hasOwnProperty.call(scannedQtys, it.product_id));
    const filteredItems = scannedItemsOnly.filter((it) => {
      const q = itemSearch.trim().toLowerCase();
      if (!q) return true;
      return (
        String(it.name || '').toLowerCase().includes(q) ||
        String(it.barcode || '').toLowerCase().includes(q) ||
        String(it.sku || '').toLowerCase().includes(q)
      );
    });
    const completedCount = scannedItemsOnly.length;

    return (
      <div style={{ padding: '12px 14px 90px' }}>
        <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: 12 }}>
          <button
            type="button"
            onClick={() => setActivePo(null)}
            style={{ display: 'inline-flex', alignItems: 'center', gap: 6, background: 'transparent', border: '1px solid var(--border-light)', borderRadius: 10, padding: '6px 10px', color: 'var(--text-main)', fontWeight: 700, cursor: 'pointer' }}
          >
            <ArrowLeft size={16} /> Kembali
          </button>

          <span
            style={{
              display: 'inline-flex',
              alignItems: 'center',
              gap: 5,
              fontSize: '0.75rem',
              fontWeight: 700,
              padding: '4px 10px',
              borderRadius: 99,
              background: isOnline ? 'rgba(16,185,129,0.15)' : 'rgba(245,158,11,0.15)',
              color: isOnline ? '#10b981' : '#f59e0b',
            }}
          >
            {isOnline ? <Wifi size={14} /> : <WifiOff size={14} />}
            {isOnline ? 'Online' : 'Offline (Draft Lokal)'}
          </span>
        </div>

        <div className="mobile-card" style={{ marginBottom: 12 }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: 8 }}>
            <div>
              <div style={{ fontWeight: 800, fontSize: '1rem', color: 'var(--text-main)' }}>{activePo.po_number}</div>
              <div style={{ fontSize: '0.8rem', color: 'var(--text-muted)' }}>{activePo.supplier_name}</div>
            </div>
            <div style={{ fontWeight: 800, fontSize: '0.85rem', color: '#10b981', background: 'rgba(16,185,129,0.12)', padding: '4px 10px', borderRadius: 99 }}>
              {completedCount} / {items.length} item
            </div>
          </div>

          <form
            onSubmit={(e) => {
              e.preventDefault();
              processBarcode(barcodeInput, 'manual');
              setBarcodeInput('');
            }}
            style={{ display: 'flex', gap: 8, marginTop: 12 }}
          >
            <input
              ref={barcodeInputRef}
              type="text"
              value={barcodeInput}
              onChange={(e) => setBarcodeInput(e.target.value)}
              placeholder="Scan / ketik barcode atau SKU..."
              style={{ flex: 1, padding: '10px 12px', borderRadius: 10, border: '1px solid var(--border-light)', background: 'var(--bg-main)', color: 'var(--text-main)', fontSize: '0.9rem' }}
            />
            <button
              type="button"
              onClick={() => setIsCameraOpen((v) => !v)}
              style={{ padding: '0 12px', borderRadius: 10, border: '1px solid var(--border-light)', background: isCameraOpen ? '#ef4444' : 'var(--primary)', color: '#fff', display: 'inline-flex', alignItems: 'center', cursor: 'pointer' }}
              title="Scan Kamera"
            >
              {isCameraOpen ? <X size={18} /> : <Camera size={18} />}
            </button>
          </form>

          {isCameraOpen && (
            <div style={{ marginTop: 10 }}>
              <div id="wh-camera-reader" style={{ width: '100%' }} />
            </div>
          )}
        </div>

        {alert && (
          <div
            style={{
              marginBottom: 12,
              padding: '10px 12px',
              borderRadius: 12,
              fontSize: '0.82rem',
              fontWeight: 600,
              background: alert.type === 'error' ? 'rgba(239,68,68,0.15)' : alert.type === 'warning' ? 'rgba(245,158,11,0.15)' : 'rgba(16,185,129,0.15)',
              color: alert.type === 'error' ? '#ef4444' : alert.type === 'warning' ? '#f59e0b' : '#10b981',
            }}
          >
            {alert.text}
          </div>
        )}

        {scannedItemsOnly.length > 0 && (
          <div style={{ marginBottom: 10 }}>
            <input
              type="text"
              value={itemSearch}
              onChange={(e) => setItemSearch(e.target.value)}
              placeholder="Filter barang yang sudah di-scan..."
              style={{ width: '100%', padding: '9px 12px', borderRadius: 10, border: '1px solid var(--border-light)', background: 'var(--bg-card)', color: 'var(--text-main)', fontSize: '0.85rem' }}
            />
          </div>
        )}

        <div style={{ display: 'flex', flexDirection: 'column', gap: 8, marginBottom: 14 }}>
          {scannedItemsOnly.length === 0 ? (
            <div className="mobile-card" style={{ textAlign: 'center', padding: '1.5rem 1rem', color: 'var(--text-muted)', fontSize: '0.84rem' }}>
              Belum ada barang yang di-scan. Silakan scan barcode fisik barang atau gunakan kamera di atas untuk memunculkan item.
            </div>
          ) : filteredItems.map((it) => {
            const rawVal = scannedQtys[it.product_id] ?? '';
            const qty = rawVal === '' ? 0 : Number(rawVal || 0);
            const isOver = qty > Number(it.qty_po || 0);
            const isMatch = qty > 0 && qty === Number(it.qty_po || 0);
            return (
              <div
                key={it.product_id}
                className="mobile-card"
                style={{
                  padding: '10px 12px',
                  borderColor: isOver ? 'rgba(245,158,11,0.5)' : isMatch ? 'rgba(16,185,129,0.5)' : undefined,
                }}
              >
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 10 }}>
                  <div style={{ flex: 1, minWidth: 0 }}>
                    <div style={{ fontWeight: 700, fontSize: '0.88rem', color: 'var(--text-main)' }}>{it.name}</div>
                    <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)', fontFamily: 'monospace' }}>
                      {it.barcode || it.sku} &bull; Sisa PO: <strong>{it.qty_po}</strong>
                    </div>
                  </div>
                  <div style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
                    <button
                      type="button"
                      onClick={() => updateItemQty(it.product_id, qty - 1)}
                      style={{ width: 30, height: 30, borderRadius: 8, border: '1px solid var(--border-light)', background: 'var(--bg-main)', color: 'var(--text-main)', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', cursor: 'pointer' }}
                    >
                      <Minus size={14} />
                    </button>
                    <form
                      onSubmit={(e) => {
                        e.preventDefault();
                        handleQtyEnter(it.product_id);
                      }}
                      style={{ margin: 0 }}
                    >
                      <input
                        ref={(el) => { qtyInputRefs.current[it.product_id] = el; }}
                        type="number"
                        inputMode="numeric"
                        min="0"
                        enterKeyHint="go"
                        value={rawVal}
                        onFocus={(e) => e.target.select()}
                        onChange={(e) => updateItemQty(it.product_id, e.target.value)}
                        onKeyDown={(e) => {
                          if (e.key === 'Enter' || e.keyCode === 13) {
                            e.preventDefault();
                            handleQtyEnter(it.product_id);
                          }
                        }}
                        style={{ width: 54, textAlign: 'center', padding: '5px 4px', borderRadius: 8, border: '1px solid var(--border-light)', background: 'var(--bg-main)', color: isOver ? '#f59e0b' : 'var(--text-main)', fontWeight: 800, fontSize: '0.9rem' }}
                      />
                    </form>
                    <button
                      type="button"
                      onClick={() => updateItemQty(it.product_id, qty + 1)}
                      style={{ width: 30, height: 30, borderRadius: 8, border: 'none', background: '#10b981', color: '#fff', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', cursor: 'pointer' }}
                    >
                      <Plus size={14} />
                    </button>
                    <button
                      type="button"
                      onClick={() => removeScannedItem(it.product_id)}
                      title="Hapus dari daftar"
                      style={{ width: 26, height: 30, borderRadius: 8, border: 'none', background: 'rgba(239,68,68,0.12)', color: '#ef4444', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', cursor: 'pointer' }}
                    >
                      <X size={14} />
                    </button>
                  </div>
                </div>
              </div>
            );
          })}
        </div>

        <div className="mobile-card" style={{ marginBottom: 12 }}>
          <label style={{ display: 'block', fontSize: '0.78rem', fontWeight: 700, color: 'var(--text-muted)', marginBottom: 6 }}>
            CATATAN PENGECEKAN (OPSIONAL)
          </label>
          <textarea
            rows={2}
            value={notes}
            onChange={(e) => {
              setNotes(e.target.value);
              if (activePo) saveLocalDraft(activePo.id, scannedQtys, e.target.value);
            }}
            placeholder="Catatan selisih / kondisi barang..."
            style={{ width: '100%', padding: '8px 10px', borderRadius: 10, border: '1px solid var(--border-light)', background: 'var(--bg-main)', color: 'var(--text-main)', fontSize: '0.85rem' }}
          />
        </div>

        <button
          type="button"
          disabled={isSubmitting}
          onClick={handleSubmit}
          style={{
            width: '100%',
            padding: '14px',
            borderRadius: 14,
            border: 'none',
            background: isOnline ? 'linear-gradient(135deg, #10b981 0%, #059669 100%)' : '#64748b',
            color: '#fff',
            fontWeight: 800,
            fontSize: '0.95rem',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            gap: 8,
            cursor: isSubmitting ? 'wait' : 'pointer',
          }}
        >
          <Save size={18} />
          {isSubmitting
            ? 'Menyimpan...'
            : isOnline
              ? 'SIMPAN HASIL PENGECEKAN'
              : 'OFFLINE — NAIK KE AREA BERSINYAL UNTUK SIMPAN'}
        </button>
      </div>
    );
  }

  // RENDER: PO & SUPPLIER SELECTION SCREEN
  return (
    <div style={{ padding: '12px 14px 90px' }}>
      <div className="mobile-card" style={{ marginBottom: 14 }}>
        <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, marginBottom: 10 }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
            <div style={{ width: 40, height: 40, borderRadius: 12, background: 'rgba(16,185,129,0.15)', color: '#10b981', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
              <PackageCheck size={22} />
            </div>
            <div>
              <div style={{ fontWeight: 800, fontSize: '1.05rem', color: 'var(--text-main)' }}>Pengecekan Gudang</div>
              <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)' }}>
                {syncData?.syncedAt
                  ? `Sinkron: ${new Date(syncData.syncedAt).toLocaleString('id-ID')} (${purchaseOrders.length} PO)`
                  : 'Belum ada data offline tersimpan'}
              </div>
            </div>
          </div>

          <button
            type="button"
            disabled={isSyncing || !isOnline}
            onClick={() => handleSync(false)}
            style={{
              display: 'inline-flex',
              alignItems: 'center',
              gap: 6,
              padding: '8px 12px',
              borderRadius: 10,
              border: 'none',
              background: isOnline ? '#10b981' : '#64748b',
              color: '#fff',
              fontWeight: 700,
              fontSize: '0.8rem',
              cursor: isOnline ? 'pointer' : 'not-allowed',
            }}
          >
            <RefreshCw size={14} className={isSyncing ? 'animate-spin' : ''} />
            {isSyncing ? 'Memuat...' : 'Sinkron'}
          </button>
        </div>

        {!isOnline && (
          <div style={{ padding: '8px 10px', borderRadius: 10, background: 'rgba(245,158,11,0.12)', color: '#f59e0b', fontSize: '0.78rem', fontWeight: 600, display: 'flex', alignItems: 'center', gap: 6 }}>
            <WifiOff size={15} />
            Mode Offline aktif: Anda tetap bisa scan dari data PO tersimpan. Simpan wajib saat online.
          </div>
        )}
      </div>

      {alert && (
        <div
          style={{
            marginBottom: 12,
            padding: '10px 12px',
            borderRadius: 12,
            fontSize: '0.82rem',
            fontWeight: 600,
            display: 'flex',
            alignItems: 'center',
            gap: 8,
            background: alert.type === 'error' ? 'rgba(239,68,68,0.15)' : alert.type === 'warning' ? 'rgba(245,158,11,0.15)' : 'rgba(16,185,129,0.15)',
            color: alert.type === 'error' ? '#ef4444' : alert.type === 'warning' ? '#f59e0b' : '#10b981',
          }}
        >
          {alert.type === 'success' ? <CheckCircle2 size={16} /> : <AlertTriangle size={16} />}
          <span>{alert.text}</span>
        </div>
      )}

      <div className="mobile-card" style={{ marginBottom: 14 }}>
        {!user?.branch_id && branches.length > 0 && (
          <div style={{ marginBottom: 12 }}>
            <label style={{ display: 'block', fontSize: '0.78rem', fontWeight: 700, color: 'var(--text-muted)', marginBottom: 6 }}>
              CABANG GUDANG
            </label>
            <select
              value={selectedBranchId}
              onChange={(e) => setSelectedBranchId(e.target.value)}
              style={{ width: '100%', padding: '10px 12px', borderRadius: 10, border: '1px solid var(--border-light)', background: 'var(--bg-main)', color: 'var(--text-main)', fontSize: '0.9rem', fontWeight: 600 }}
            >
              <option value="">-- Semua Cabang --</option>
              {branches.map((b) => (
                <option key={b.id} value={b.id}>{b.name}</option>
              ))}
            </select>
          </div>
        )}

        <div style={{ marginBottom: 12 }}>
          <label style={{ display: 'block', fontSize: '0.78rem', fontWeight: 700, color: 'var(--text-muted)', marginBottom: 6 }}>
            SUPPLIER / VENDOR ({filteredSuppliers.length})
          </label>
          <div style={{ position: 'relative', marginBottom: 8 }}>
            <Search size={15} style={{ position: 'absolute', left: 11, top: '50%', transform: 'translateY(-50%)', color: 'var(--text-muted)' }} />
            <input
              type="text"
              value={supplierSearch}
              onChange={(e) => setSupplierSearch(e.target.value)}
              placeholder="Ketik nama supplier untuk mencari..."
              style={{ width: '100%', padding: '10px 12px 10px 34px', borderRadius: 10, border: '1px solid var(--border-light)', background: 'var(--bg-main)', color: 'var(--text-main)', fontSize: '0.88rem' }}
            />
          </div>
          <select
            value={selectedSupplierId}
            onChange={(e) => setSelectedSupplierId(e.target.value)}
            style={{ width: '100%', padding: '10px 12px', borderRadius: 10, border: '1px solid var(--border-light)', background: 'var(--bg-main)', color: 'var(--text-main)', fontSize: '0.9rem', fontWeight: 600 }}
          >
            <option value="">-- Pilih Supplier --</option>
            {filteredSuppliers.map((s) => (
              <option key={s.id} value={s.id}>{s.name}</option>
            ))}
          </select>
        </div>

        <label style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 12, fontSize: '0.83rem', fontWeight: 600, color: 'var(--text-main)', cursor: 'pointer' }}>
          <input type="checkbox" checked={autoLastPo} onChange={(e) => setAutoLastPo(e.target.checked)} />
          Otomatis Pilih PO Terakhir dari Supplier Ini
        </label>

        <div style={{ marginBottom: 14 }}>
          <label style={{ display: 'block', fontSize: '0.78rem', fontWeight: 700, color: 'var(--text-muted)', marginBottom: 6 }}>
            NOMOR PURCHASE ORDER (PO)
          </label>
          <select
            value={selectedPoId}
            onChange={(e) => setSelectedPoId(e.target.value)}
            style={{ width: '100%', padding: '10px 12px', borderRadius: 10, border: '1px solid var(--border-light)', background: 'var(--bg-main)', color: 'var(--text-main)', fontSize: '0.9rem', fontWeight: 600 }}
          >
            <option value="">{selectedSupplierId ? '-- Pilih PO --' : '-- Pilih Supplier Terlebih Dahulu --'}</option>
            {filteredPOs.map((po) => (
              <option key={po.id} value={po.id}>
                {po.po_number} ({po.items?.length || 0} item){hasLocalDraft(po.id) ? ' [Ada Draft]' : ''}
              </option>
            ))}
          </select>
        </div>

        <button
          type="button"
          disabled={!selectedPoId}
          onClick={() => {
            const po = purchaseOrders.find((p) => String(p.id) === String(selectedPoId));
            openPoForScan(po);
          }}
          style={{
            width: '100%',
            padding: '13px',
            borderRadius: 12,
            border: 'none',
            background: selectedPoId ? 'linear-gradient(135deg, #10b981 0%, #059669 100%)' : '#64748b',
            color: '#fff',
            fontWeight: 800,
            fontSize: '0.92rem',
            cursor: selectedPoId ? 'pointer' : 'not-allowed',
          }}
        >
          LANJUT PENGECEKAN FISIK &rarr;
        </button>
      </div>

      {recentChecks.length > 0 && (
        <div className="mobile-card">
          <div style={{ fontWeight: 800, fontSize: '0.92rem', marginBottom: 10, color: 'var(--text-main)' }}>
            Pengecekan Terbaru
          </div>
          <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
            {recentChecks.map((rc) => (
              <div key={rc.id} style={{ padding: '10px 12px', borderRadius: 10, border: '1px solid var(--border-light)', display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8 }}>
                <div>
                  <div style={{ fontWeight: 700, fontSize: '0.85rem', color: 'var(--text-main)' }}>{rc.po_number}</div>
                  <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)' }}>
                    {rc.supplier_name} &bull; {rc.checker_name}
                  </div>
                </div>
                <span style={{ fontSize: '0.72rem', fontWeight: 800, padding: '3px 8px', borderRadius: 99, background: 'rgba(16,185,129,0.12)', color: '#10b981' }}>
                  {rc.status}
                </span>
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}
