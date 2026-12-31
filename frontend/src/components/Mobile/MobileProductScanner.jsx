import React, { useState, useEffect, useRef } from 'react';
import { Html5QrcodeScanner } from 'html5-qrcode';
import { 
  Camera, 
  Search, 
  Barcode, 
  MapPin, 
  Layers, 
  Tag, 
  X, 
  RotateCcw, 
  CheckCircle2, 
  AlertCircle,
  Store,
  ArrowRight,
  History,
  Printer,
  Plus,
  Minus,
  Trash2,
  Send,
  ChevronDown,
  ChevronUp
} from 'lucide-react';

export function MobileProductScanner({ user, authToken }) {
  const [scannedProduct, setScannedProduct] = useState(null);
  const [isScanning, setIsScanning] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);
  const scannerRef = useRef(null);
  const [productsCache, setProductsCache] = useState([]);
  const [recentScans, setRecentScans] = useState([]);
  const [manualCode, setManualCode] = useState('');
  
  const [branches, setBranches] = useState([]);
  const [selectedBranchId, setSelectedBranchId] = useState(user?.branch_id || '');

  // Fetch branches if user has no default branch or is ADMIN
  const isAdmin = ['ADMIN', 'SUPER_ADMIN'].includes(user?.role?.toUpperCase());
  const showBranchSelector = !user?.branch_id || isAdmin;

  // Barcode Print Draft Queue State
  const queueStorageKey = `pwa_barcode_draft_queue_${selectedBranchId || 'default'}`;
  const [printQueue, setPrintQueue] = useState([]);
  const [autoAddToQueue, setAutoAddToQueue] = useState(false);
  const autoAddRef = useRef(false);
  const [draftTitle, setDraftTitle] = useState('');
  const [savingDraft, setSavingDraft] = useState(false);
  const [draftFeedback, setDraftFeedback] = useState(null);
  const [submittedDrafts, setSubmittedDrafts] = useState([]);
  const [showSubmittedDrafts, setShowSubmittedDrafts] = useState(false);

  useEffect(() => {
    autoAddRef.current = autoAddToQueue;
  }, [autoAddToQueue]);

  // Load local draft queue per branch
  useEffect(() => {
    try {
      const saved = JSON.parse(localStorage.getItem(queueStorageKey) || '[]');
      setPrintQueue(Array.isArray(saved) ? saved : []);
    } catch {
      setPrintQueue([]);
    }
  }, [queueStorageKey]);

  // Persist local draft queue per branch
  useEffect(() => {
    try {
      localStorage.setItem(queueStorageKey, JSON.stringify(printQueue));
    } catch (e) {
      console.error('Gagal menyimpan antrean lokal', e);
    }
  }, [printQueue, queueStorageKey]);

  const fetchSubmittedDrafts = () => {
    if (!authToken) return;
    const qs = selectedBranchId ? `?branch_id=${encodeURIComponent(selectedBranchId)}` : '';
    fetch(`/api/v1/barcode-drafts${qs}`, {
      headers: { 'Authorization': `Bearer ${authToken}`, 'Accept': 'application/json' }
    })
      .then(res => res.ok ? res.json() : { data: [] })
      .then(json => setSubmittedDrafts(Array.isArray(json?.data) ? json.data : []))
      .catch(() => {});
  };

  useEffect(() => {
    if (showBranchSelector && !selectedBranchId) return;
    fetchSubmittedDrafts();
  }, [authToken, selectedBranchId, showBranchSelector]);

  useEffect(() => {
    if (showBranchSelector) {
      fetch('/api/v1/branches', { headers: { 'Authorization': `Bearer ${authToken}` } })
        .then(res => res.json())
        .then(data => {
          setBranches(data);
          if (data.length > 0 && !selectedBranchId) {
            setSelectedBranchId(data[0].id);
          }
        })
        .catch(err => console.error(err));
    }
  }, [user, authToken, selectedBranchId, showBranchSelector]);

  // Load all products to cache for fast lookup
  useEffect(() => {
    if (showBranchSelector && !selectedBranchId) return;

    fetch(`/api/v1/products?branch_id=${selectedBranchId}`, {
      headers: { 'Authorization': `Bearer ${authToken}` }
    })
      .then(res => res.json())
      .then(data => setProductsCache(data))
      .catch(err => console.error("Gagal load products cache", err));
  }, [authToken, selectedBranchId, user]);

  useEffect(() => {
    if (isScanning) {
      scannerRef.current = new Html5QrcodeScanner(
        "reader",
        { fps: 15, qrbox: { width: 260, height: 140 } },
        false
      );

      scannerRef.current.render((decodedText) => {
        scannerRef.current.clear().catch(e => console.error(e));
        setIsScanning(false);
        handleLookup(decodedText);
      }, (errorMessage) => {
        // ignore scan errors
      });
    }

    return () => {
      if (scannerRef.current) {
        scannerRef.current.clear().catch(e => console.error(e));
        scannerRef.current = null;
      }
    };
  }, [isScanning]);

  const handleLookup = (barcode) => {
    if (!barcode) return;
    setError(null);
    setLoading(true);

    const term = barcode.trim().toLowerCase();
    // Cari di local cache dulu (dukung barcode utama, SKU, multi barcode, dan nama)
    const found = productsCache.find(p => {
      const bc = (p.barcode || '').toLowerCase();
      const sku = (p.sku || '').toLowerCase();
      const name = (p.name || '').toLowerCase();
      const addBc = Array.isArray(p.metadata?.additional_barcodes)
        ? p.metadata.additional_barcodes.map(b => String(b).toLowerCase())
        : [];
      return bc === term || sku === term || addBc.includes(term) || name.includes(term);
    });
    
    if (found) {
      setScannedProduct(found);
      // Tambah ke riwayat scan (max 5)
      setRecentScans(prev => {
        const filtered = prev.filter(item => item.id !== found.id);
        return [found, ...filtered].slice(0, 5);
      });
      if (autoAddRef.current) {
        addToPrintQueue(found, barcode, 1);
      }
    } else {
      setError(`Produk "${barcode}" tidak ditemukan di database cabang ini.`);
      setScannedProduct(null);
    }
    setLoading(false);
  };

  const addToPrintQueue = (product, scannedBarcode = null, qty = 1) => {
    if (!product?.id) return;
    setPrintQueue(prev => {
      const idx = prev.findIndex(item => item.product_id === product.id);
      if (idx >= 0) {
        const updated = [...prev];
        updated[idx] = { ...updated[idx], copies: (updated[idx].copies || 1) + qty };
        return updated;
      }
      return [
        ...prev,
        {
          product_id: product.id,
          name: product.name,
          sku: product.sku || '-',
          barcode: product.barcode || '-',
          price: Number(product.harga_jual_1 || product.selling_price || 0),
          copies: Math.max(1, qty),
          scanned_barcode: scannedBarcode || product.barcode || product.sku || null,
        }
      ];
    });
    setDraftFeedback({ type: 'success', text: `"${product.name}" ditambahkan ke antrean cetak.` });
  };

  const updateQueueCopies = (productId, nextCopies) => {
    const val = Math.max(1, parseInt(nextCopies, 10) || 1);
    setPrintQueue(prev => prev.map(item => item.product_id === productId ? { ...item, copies: val } : item));
  };

  const removeFromQueue = (productId) => {
    setPrintQueue(prev => prev.filter(item => item.product_id !== productId));
  };

  const handleSaveDraftToServer = async () => {
    if (printQueue.length === 0 || savingDraft) return;
    setSavingDraft(true);
    setDraftFeedback(null);

    try {
      const res = await fetch('/api/v1/barcode-drafts', {
        method: 'POST',
        headers: {
          'Authorization': `Bearer ${authToken}`,
          'Content-Type': 'application/json',
          'Accept': 'application/json',
        },
        body: JSON.stringify({
          branch_id: selectedBranchId || null,
          title: draftTitle.trim() || null,
          items: printQueue.map(item => ({
            product_id: item.product_id,
            copies: Math.max(1, parseInt(item.copies, 10) || 1),
            scanned_barcode: item.scanned_barcode || null,
          })),
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        throw new Error(data?.message || 'Gagal menyimpan draft cetak barcode.');
      }

      setPrintQueue([]);
      setDraftTitle('');
      setDraftFeedback({
        type: 'success',
        text: `Draft ${data?.data?.draft_number || ''} berhasil dikirim! Siap dicetak di menu Cetak Barcode PC.`,
      });
      fetchSubmittedDrafts();
    } catch (err) {
      setDraftFeedback({
        type: 'error',
        text: err.message || 'Gagal menghubungi server saat menyimpan draft.',
      });
    } finally {
      setSavingDraft(false);
    }
  };

  const handleDeleteSubmittedDraft = async (draftId) => {
    try {
      const res = await fetch(`/api/v1/barcode-drafts/${draftId}`, {
        method: 'DELETE',
        headers: { 'Authorization': `Bearer ${authToken}`, 'Accept': 'application/json' },
      });
      if (res.ok) {
        fetchSubmittedDrafts();
      }
    } catch {}
  };

  const formatCurrency = (val) => new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 }).format(val || 0);
  const formatQty = (val) => new Intl.NumberFormat('id-ID', { maximumFractionDigits: 3 }).format(Number(val ?? 0));

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '1.25rem', animation: 'fadeIn 0.3s ease-out' }}>
      
      {/* Title */}
      <div>
        <div style={{ fontSize: '0.8rem', color: 'var(--text-muted)', textTransform: 'uppercase', letterSpacing: '0.5px', fontWeight: 600 }}>
          Pemeriksaan Produk
        </div>
        <h2 style={{ fontSize: '1.4rem', fontWeight: 800, margin: 0, color: 'var(--text-main)' }}>
          Cek Harga & Stok
        </h2>
      </div>

      {/* Branch Selector */}
      {showBranchSelector && (
        <div style={{ background: 'var(--bg-card)', border: '1px solid var(--border-light)', padding: '0.75rem 1rem', borderRadius: '16px', display: 'flex', alignItems: 'center', gap: '0.75rem' }}>
          <Store size={18} color="#10b981" />
          <div style={{ flex: 1 }}>
            <div style={{ fontSize: '0.7rem', color: 'var(--text-muted)' }}>Cabang Aktif (Admin)</div>
            <select 
              value={selectedBranchId} 
              onChange={(e) => setSelectedBranchId(e.target.value)}
              style={{ width: '100%', cursor: 'pointer', border: 'none', background: 'transparent', color: 'var(--text-main)', fontWeight: 700, fontSize: '0.9rem', outline: 'none' }}
            >
              <option value="" disabled style={{ background: 'var(--bg-dark)' }}>-- Pilih Cabang --</option>
              {branches.map(b => (
                <option key={b.id} value={b.id} style={{ background: 'var(--bg-dark)' }}>{b.name}</option>
              ))}
            </select>
          </div>
        </div>
      )}

      {/* Main Scanner Launcher / Viewfinder */}
      {!isScanning ? (
        <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
          {/* Big Tap to Scan Camera Button */}
          <button 
            onClick={() => setIsScanning(true)}
            style={{ 
              width: '100%', 
              padding: '1.75rem 1rem', 
              borderRadius: '24px', 
              background: 'linear-gradient(135deg, rgba(16, 185, 129, 0.2) 0%, rgba(5, 150, 105, 0.08) 100%)',
              border: '2px dashed rgba(16, 185, 129, 0.4)',
              color: 'var(--text-main)',
              display: 'flex',
              flexDirection: 'column',
              alignItems: 'center',
              justifyContent: 'center',
              gap: '0.75rem',
              cursor: 'pointer',
              boxShadow: '0 8px 24px rgba(16, 185, 129, 0.1)',
              transition: 'all 0.2s ease'
            }}
          >
            <div style={{ background: 'linear-gradient(135deg, #10b981 0%, #059669 100%)', width: '56px', height: '56px', borderRadius: '20px', display: 'flex', alignItems: 'center', justifyContent: 'center', color: 'white', boxShadow: '0 6px 18px rgba(16, 185, 129, 0.4)' }}>
              <Camera size={28} />
            </div>
            <div>
              <div style={{ fontSize: '1.1rem', fontWeight: 800 }}>TAP UNTUK SCAN BARCODE KAMERA</div>
              <div style={{ fontSize: '0.78rem', color: 'var(--text-muted)', marginTop: '2px' }}>Gunakan kamera HP untuk memindai otomatis</div>
            </div>
          </button>
          
          {/* Batch Auto-Add Toggle */}
          <label style={{
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'space-between',
            gap: '0.75rem',
            background: autoAddToQueue ? 'rgba(16, 185, 129, 0.12)' : 'var(--bg-card)',
            border: autoAddToQueue ? '1px solid rgba(16, 185, 129, 0.4)' : '1px solid var(--border-light)',
            padding: '0.7rem 1rem',
            borderRadius: '14px',
            cursor: 'pointer'
          }}>
            <div>
              <div style={{ fontSize: '0.85rem', fontWeight: 700, color: 'var(--text-main)' }}>
                Auto-Masuk Antrean Cetak saat Scan
              </div>
              <div style={{ fontSize: '0.72rem', color: 'var(--text-muted)' }}>
                Setiap scan berhasil otomatis masuk antrean (Qty default: 1)
              </div>
            </div>
            <input
              type="checkbox"
              checked={autoAddToQueue}
              onChange={(e) => setAutoAddToQueue(e.target.checked)}
              style={{ width: '18px', height: '18px', accentColor: '#10b981', cursor: 'pointer' }}
            />
          </label>

          {/* Manual Input Search Bar */}
          <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', background: 'var(--bg-card)', padding: '6px 6px 6px 14px', borderRadius: '16px', border: '1px solid var(--border-light)' }}>
            <Search size={18} color="var(--text-muted)" />
            <input 
              type="text" 
              value={manualCode}
              onChange={(e) => setManualCode(e.target.value)}
              style={{ flex: 1, padding: '0.65rem 0', background: 'transparent', border: 'none', color: 'var(--text-main)', outline: 'none', fontSize: '0.9rem', fontWeight: 600 }}
              placeholder="Atau ketik Barcode / SKU / Nama Produk..."
              onKeyDown={(e) => {
                if (e.key === 'Enter' && manualCode.trim() !== '') {
                  handleLookup(manualCode);
                }
              }}
            />
            {manualCode && (
              <button 
                onClick={() => setManualCode('')}
                style={{ background: 'none', border: 'none', color: 'var(--text-muted)', cursor: 'pointer', padding: '4px' }}
              >
                <X size={16} />
              </button>
            )}
            <button 
              onClick={() => handleLookup(manualCode)}
              style={{ padding: '0.65rem 1.25rem', borderRadius: '12px', background: '#10b981', border: 'none', color: 'white', fontWeight: 700, fontSize: '0.85rem', cursor: 'pointer' }}
            >
              Cari
            </button>
          </div>
        </div>
      ) : (
        /* Active Scanner Reticle View */
        <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
          <div className="scanner-reticle-box">
            <div className="scanner-laser-line"></div>
            <div id="reader" style={{ width: '100%', minHeight: '260px' }}></div>
          </div>

          <button 
            onClick={() => setIsScanning(false)}
            style={{ width: '100%', padding: '0.9rem', borderRadius: '16px', background: 'rgba(239, 68, 68, 0.15)', border: '1px solid rgba(239, 68, 68, 0.3)', color: '#ef4444', fontWeight: 700, fontSize: '0.9rem', cursor: 'pointer' }}
          >
            Batal Pemindaian
          </button>
        </div>
      )}

      {/* Loading Spinner */}
      {loading && (
        <div style={{ textAlign: 'center', padding: '2rem' }}>
          <div className="spin" style={{ width: '32px', height: '32px', border: '3px solid #10b981', borderTopColor: 'transparent', borderRadius: '50%', margin: '0 auto' }}></div>
          <div style={{ fontSize: '0.85rem', color: 'var(--text-muted)', marginTop: '0.75rem' }}>Mencari data produk...</div>
        </div>
      )}

      {/* Error Message */}
      {error && !loading && (
        <div style={{ background: 'rgba(239, 68, 68, 0.1)', color: '#ef4444', padding: '1rem 1.25rem', borderRadius: '16px', border: '1px solid rgba(239, 68, 68, 0.25)', display: 'flex', alignItems: 'center', gap: '0.75rem' }}>
          <AlertCircle size={22} style={{ flexShrink: 0 }} />
          <div style={{ fontSize: '0.88rem', fontWeight: 600 }}>{error}</div>
        </div>
      )}

      {/* Scanned Product Card Sheet */}
      {scannedProduct && !loading && (
        <div className="pwa-card" style={{ animation: 'slideUp 0.3s cubic-bezier(0.16, 1, 0.3, 1)', border: '1px solid rgba(16, 185, 129, 0.3)' }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', marginBottom: '0.75rem' }}>
            <span style={{ fontSize: '0.7rem', fontWeight: 800, color: '#10b981', background: 'rgba(16, 185, 129, 0.12)', padding: '4px 10px', borderRadius: '99px', letterSpacing: '0.5px' }}>
              PRODUK DITEMUKAN
            </span>
            <button 
              onClick={() => setScannedProduct(null)} 
              style={{ background: 'none', border: 'none', color: 'var(--text-muted)', cursor: 'pointer', padding: '2px' }}
            >
              <X size={18} />
            </button>
          </div>

          <h3 style={{ fontSize: '1.25rem', fontWeight: 800, margin: '0 0 1rem', color: 'var(--text-main)', lineHeight: 1.3 }}>
            {scannedProduct.name}
          </h3>

          <div style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem' }}>
            {/* Barcode & SKU */}
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', paddingBottom: '0.5rem', borderBottom: '1px solid var(--border-light)' }}>
              <span style={{ color: 'var(--text-muted)', fontSize: '0.85rem', display: 'flex', alignItems: 'center', gap: '6px' }}>
                <Barcode size={16} /> Barcode / SKU
              </span>
              <span style={{ fontWeight: 700, fontSize: '0.9rem' }}>{scannedProduct.barcode || scannedProduct.sku}</span>
            </div>

            {/* Selling Price */}
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', paddingBottom: '0.5rem', borderBottom: '1px solid var(--border-light)' }}>
              <span style={{ color: 'var(--text-muted)', fontSize: '0.85rem', display: 'flex', alignItems: 'center', gap: '6px' }}>
                <Tag size={16} color="#10b981" /> Harga Jual Utama
              </span>
              <span style={{ fontWeight: 900, fontSize: '1.2rem', color: '#10b981' }}>{formatCurrency(scannedProduct.harga_jual_1)}</span>
            </div>

            {/* Tier Price 2 if exists */}
            {scannedProduct.harga_jual_2 > 0 && (
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', paddingBottom: '0.5rem', borderBottom: '1px solid var(--border-light)' }}>
                <span style={{ color: 'var(--text-muted)', fontSize: '0.85rem' }}>Harga Grosir (Tier 2)</span>
                <span style={{ fontWeight: 700, fontSize: '0.95rem' }}>{formatCurrency(scannedProduct.harga_jual_2)}</span>
              </div>
            )}

            {/* Stock Quantity Status */}
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', paddingBottom: '0.5rem', borderBottom: '1px solid var(--border-light)' }}>
              <span style={{ color: 'var(--text-muted)', fontSize: '0.85rem', display: 'flex', alignItems: 'center', gap: '6px' }}>
                <Layers size={16} /> Sisa Stok Sistem
              </span>
              <div style={{ textAlign: 'right' }}>
                {(() => {
                  const rawStock = Number(
                    scannedProduct.quantity_on_hand !== undefined
                      ? scannedProduct.quantity_on_hand
                      : scannedProduct.stock_quantity
                  ) || 0;
                  return (
                    <span style={{
                      fontWeight: 900,
                      fontSize: '1.1rem',
                      color: rawStock <= 0 ? '#ef4444' : (rawStock < 5 ? '#f59e0b' : '#10b981')
                    }}>
                      {formatQty(rawStock)}
                    </span>
                  );
                })()}
                <span style={{ fontSize: '0.8rem', color: 'var(--text-muted)', marginLeft: '4px' }}>
                  {scannedProduct.unit_of_measure || 'Pcs'}
                </span>
              </div>
            </div>

            {/* Rack Location */}
            {scannedProduct.rack_code && (
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                <span style={{ color: 'var(--text-muted)', fontSize: '0.85rem', display: 'flex', alignItems: 'center', gap: '6px' }}>
                  <MapPin size={16} color="#6366f1" /> Lokasi Rak
                </span>
                <span style={{ fontWeight: 700, background: 'rgba(99, 102, 241, 0.15)', color: '#6366f1', padding: '2px 10px', borderRadius: '8px', fontSize: '0.85rem' }}>
                  {scannedProduct.rack_code}
                </span>
              </div>
            )}
          </div>

          <div style={{ display: 'flex', flexDirection: 'column', gap: '0.6rem', marginTop: '1.25rem' }}>
            <button
              onClick={() => addToPrintQueue(scannedProduct, scannedProduct.barcode || manualCode, 1)}
              style={{
                width: '100%',
                padding: '0.9rem',
                borderRadius: '14px',
                background: 'linear-gradient(135deg, #10b981 0%, #059669 100%)',
                border: 'none',
                color: 'white',
                fontWeight: 800,
                fontSize: '0.92rem',
                cursor: 'pointer',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                gap: '8px',
                boxShadow: '0 4px 14px rgba(16, 185, 129, 0.3)'
              }}
            >
              <Printer size={18} />
              + Antrean Cetak Barcode (Qty: 1)
            </button>

            <button 
              onClick={() => setScannedProduct(null)}
              style={{ width: '100%', padding: '0.8rem', borderRadius: '14px', background: 'rgba(255,255,255,0.08)', border: '1px solid var(--border-light)', color: 'var(--text-main)', fontWeight: 700, fontSize: '0.88rem', cursor: 'pointer' }}
            >
              Selesai / Scan Selanjutnya
            </button>
          </div>
        </div>
      )}

      {/* Draft Feedback Banner */}
      {draftFeedback && (
        <div style={{
          background: draftFeedback.type === 'success' ? 'rgba(16, 185, 129, 0.12)' : 'rgba(239, 68, 68, 0.12)',
          border: `1px solid ${draftFeedback.type === 'success' ? 'rgba(16, 185, 129, 0.35)' : 'rgba(239, 68, 68, 0.35)'}`,
          color: draftFeedback.type === 'success' ? '#10b981' : '#ef4444',
          padding: '0.85rem 1rem',
          borderRadius: '14px',
          fontSize: '0.84rem',
          fontWeight: 700,
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'space-between',
          gap: '0.5rem'
        }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
            {draftFeedback.type === 'success' ? <CheckCircle2 size={18} /> : <AlertCircle size={18} />}
            <span>{draftFeedback.text}</span>
          </div>
          <button onClick={() => setDraftFeedback(null)} style={{ background: 'none', border: 'none', color: 'inherit', cursor: 'pointer' }}>
            <X size={16} />
          </button>
        </div>
      )}

      {/* Antrean Draft Cetak Barcode Panel */}
      {printQueue.length > 0 && (
        <div className="pwa-card" style={{ border: '1px solid rgba(99, 102, 241, 0.35)' }}>
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: '0.85rem' }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
              <Printer size={18} color="#6366f1" />
              <div>
                <div style={{ fontSize: '0.95rem', fontWeight: 800, color: 'var(--text-main)' }}>
                  Antrean Draft Cetak ({printQueue.length} Produk)
                </div>
                <div style={{ fontSize: '0.72rem', color: 'var(--text-muted)' }}>
                  Total {printQueue.reduce((sum, i) => sum + (i.copies || 1), 0)} lembar • Siap dikirim ke PC Printer
                </div>
              </div>
            </div>
            <button
              onClick={() => setPrintQueue([])}
              style={{ background: 'none', border: 'none', color: '#ef4444', fontSize: '0.75rem', fontWeight: 700, cursor: 'pointer' }}
            >
              Kosongkan
            </button>
          </div>

          <div style={{ display: 'flex', flexDirection: 'column', gap: '0.6rem', maxHeight: '280px', overflowY: 'auto', marginBottom: '0.9rem' }}>
            {printQueue.map((item) => (
              <div key={item.product_id} style={{
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'space-between',
                gap: '0.5rem',
                padding: '0.65rem 0.75rem',
                borderRadius: '12px',
                background: 'rgba(255,255,255,0.04)',
                border: '1px solid var(--border-light)'
              }}>
                <div style={{ flex: 1, minWidth: 0 }}>
                  <div style={{ fontWeight: 700, fontSize: '0.85rem', color: 'var(--text-main)', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
                    {item.name}
                  </div>
                  <div style={{ fontSize: '0.72rem', color: 'var(--text-muted)' }}>
                    {item.barcode} • {formatCurrency(item.price)}
                  </div>
                </div>

                <div style={{ display: 'flex', alignItems: 'center', gap: '4px' }}>
                  <button
                    onClick={() => updateQueueCopies(item.product_id, (item.copies || 1) - 1)}
                    style={{ width: '28px', height: '28px', borderRadius: '8px', border: '1px solid var(--border-light)', background: 'transparent', color: 'var(--text-main)', display: 'flex', alignItems: 'center', justifyContent: 'center', cursor: 'pointer' }}
                  >
                    <Minus size={14} />
                  </button>
                  <input
                    type="number"
                    min="1"
                    value={item.copies}
                    onChange={(e) => updateQueueCopies(item.product_id, e.target.value)}
                    style={{ width: '42px', textAlign: 'center', padding: '4px 2px', borderRadius: '8px', border: '1px solid var(--border-light)', background: 'transparent', color: 'var(--text-main)', fontWeight: 800, fontSize: '0.85rem' }}
                  />
                  <button
                    onClick={() => updateQueueCopies(item.product_id, (item.copies || 1) + 1)}
                    style={{ width: '28px', height: '28px', borderRadius: '8px', border: '1px solid var(--border-light)', background: 'transparent', color: 'var(--text-main)', display: 'flex', alignItems: 'center', justifyContent: 'center', cursor: 'pointer' }}
                  >
                    <Plus size={14} />
                  </button>
                  <button
                    onClick={() => removeFromQueue(item.product_id)}
                    style={{ marginLeft: '4px', background: 'none', border: 'none', color: '#ef4444', cursor: 'pointer', padding: '4px' }}
                    title="Hapus"
                  >
                    <Trash2 size={16} />
                  </button>
                </div>
              </div>
            ))}
          </div>

          <input
            type="text"
            value={draftTitle}
            onChange={(e) => setDraftTitle(e.target.value)}
            placeholder="Judul / Catatan Draft (opsional, misal: Rak Minuman)..."
            style={{
              width: '100%',
              padding: '0.65rem 0.85rem',
              borderRadius: '12px',
              border: '1px solid var(--border-light)',
              background: 'rgba(255,255,255,0.03)',
              color: 'var(--text-main)',
              fontSize: '0.84rem',
              marginBottom: '0.75rem',
              boxSizing: 'border-box',
              outline: 'none'
            }}
          />

          <button
            onClick={handleSaveDraftToServer}
            disabled={savingDraft}
            style={{
              width: '100%',
              padding: '0.9rem',
              borderRadius: '14px',
              background: savingDraft ? 'rgba(99, 102, 241, 0.5)' : 'linear-gradient(135deg, #6366f1 0%, #4f46e5 100%)',
              border: 'none',
              color: 'white',
              fontWeight: 800,
              fontSize: '0.92rem',
              cursor: savingDraft ? 'not-allowed' : 'pointer',
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              gap: '8px',
              boxShadow: '0 4px 14px rgba(99, 102, 241, 0.35)'
            }}
          >
            <Send size={17} />
            {savingDraft ? 'Menyimpan Draft...' : 'Simpan Draft ke Server (Cetak di PC)'}
          </button>
        </div>
      )}

      {/* Riwayat Draft Terkirim */}
      {submittedDrafts.length > 0 && (
        <div className="pwa-card">
          <button
            onClick={() => setShowSubmittedDrafts(prev => !prev)}
            style={{
              width: '100%',
              background: 'none',
              border: 'none',
              color: 'var(--text-main)',
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'space-between',
              cursor: 'pointer',
              padding: 0
            }}
          >
            <div style={{ fontSize: '0.84rem', fontWeight: 700, display: 'flex', alignItems: 'center', gap: '6px' }}>
              <Printer size={16} color="#10b981" />
              Draft Barcode Terkirim ({submittedDrafts.length})
            </div>
            {showSubmittedDrafts ? <ChevronUp size={18} /> : <ChevronDown size={18} />}
          </button>

          {showSubmittedDrafts && (
            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.55rem', marginTop: '0.75rem' }}>
              {submittedDrafts.slice(0, 10).map((d) => {
                const isPrinted = d.status === 'PRINTED';
                return (
                  <div key={d.id} style={{
                    padding: '0.65rem 0.75rem',
                    borderRadius: '12px',
                    background: 'rgba(255,255,255,0.03)',
                    border: '1px solid var(--border-light)',
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'space-between',
                    gap: '0.5rem'
                  }}>
                    <div style={{ minWidth: 0, flex: 1 }}>
                      <div style={{ fontWeight: 700, fontSize: '0.82rem', color: 'var(--text-main)', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
                        {d.title || d.draft_number}
                      </div>
                      <div style={{ fontSize: '0.7rem', color: 'var(--text-muted)' }}>
                        {d.draft_number} • {d.items_count || d.items?.length || 0} item ({d.items_sum_copies || 0} lbr)
                      </div>
                    </div>
                    <div style={{ display: 'flex', alignItems: 'center', gap: '6px' }}>
                      <span style={{
                        fontSize: '0.68rem',
                        fontWeight: 800,
                        padding: '3px 8px',
                        borderRadius: '99px',
                        background: isPrinted ? 'rgba(16, 185, 129, 0.15)' : 'rgba(245, 158, 11, 0.15)',
                        color: isPrinted ? '#10b981' : '#f59e0b'
                      }}>
                        {isPrinted ? 'Sudah Dicetak' : 'Menunggu Cetak'}
                      </span>
                      {!isPrinted && (
                        <button
                          onClick={() => handleDeleteSubmittedDraft(d.id)}
                          style={{ background: 'none', border: 'none', color: '#ef4444', cursor: 'pointer', padding: '2px' }}
                          title="Hapus Draft"
                        >
                          <Trash2 size={15} />
                        </button>
                      )}
                    </div>
                  </div>
                );
              })}
            </div>
          )}
        </div>
      )}

      {/* Session Recent Scans Pill History */}
      {recentScans.length > 0 && (
        <div className="pwa-card">
          <div style={{ fontSize: '0.8rem', fontWeight: 700, color: 'var(--text-muted)', marginBottom: '0.65rem', display: 'flex', alignItems: 'center', gap: '6px' }}>
            <History size={16} /> Riwayat Scan Sesi Ini
          </div>
          <div style={{ display: 'flex', gap: '0.5rem', overflowX: 'auto', paddingBottom: '4px' }}>
            {recentScans.map((prod, idx) => (
              <button
                key={idx}
                onClick={() => setScannedProduct(prod)}
                style={{
                  background: scannedProduct?.id === prod.id ? 'rgba(16, 185, 129, 0.2)' : 'rgba(255,255,255,0.05)',
                  border: scannedProduct?.id === prod.id ? '1px solid #10b981' : '1px solid var(--border-light)',
                  padding: '6px 12px',
                  borderRadius: '12px',
                  whiteSpace: 'nowrap',
                  cursor: 'pointer',
                  color: 'var(--text-main)',
                  fontSize: '0.78rem',
                  fontWeight: 600,
                  display: 'flex',
                  alignItems: 'center',
                  gap: '6px'
                }}
              >
                <span>{prod.name}</span>
                <span style={{ color: '#10b981', fontWeight: 700 }}>{formatCurrency(prod.harga_jual_1)}</span>
              </button>
            ))}
          </div>
        </div>
      )}

    </div>
  );
}
