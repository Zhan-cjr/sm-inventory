import React, { useState, useEffect, useRef } from 'react';
import { Html5Qrcode, Html5QrcodeSupportedFormats } from 'html5-qrcode';
import { 
  ClipboardCheck, 
  Search, 
  Camera, 
  Barcode, 
  Plus, 
  Minus, 
  Trash2, 
  CheckCircle2, 
  AlertTriangle, 
  X, 
  Edit,
  Printer, 
  History, 
  Play, 
  Check, 
  Layers, 
  RotateCcw,
  Sparkles,
  Store,
  Calendar,
  Eye,
  Zap,
  ZapOff,
  User
} from 'lucide-react';

export function MobileStockAudit({ user, authToken }) {
  const [activeTab, setActiveTab] = useState('active'); // 'active' or 'history'
  const [loading, setLoading] = useState(true);
  const [activeInspection, setActiveInspection] = useState(null);
  const [historyList, setHistoryList] = useState([]);
  const [racks, setRacks] = useState([]);
  
  // Branch Selector (for Admins or users without branch_id)
  const [branches, setBranches] = useState([]);
  const [selectedBranchId, setSelectedBranchId] = useState(user?.branch_id || '');
  const isAdmin = ['ADMIN', 'SUPER_ADMIN', 'SUPERADMIN'].includes(user?.role?.toUpperCase());
  const showBranchSelector = !user?.branch_id || isAdmin;

  // Modal Start New Audit state
  const [showNewModal, setShowNewModal] = useState(false);
  const [newMode, setNewMode] = useState('FREE_SCAN'); // 'FREE_SCAN' or 'RANDOM_LOTTERY'
  const [targetCount, setTargetCount] = useState(20);
  const [selectedRacks, setSelectedRacks] = useState([]);
  const [highRiskOnly, setHighRiskOnly] = useState(false);
  const [newNotes, setNewNotes] = useState('');
  const [creating, setCreating] = useState(false);

  // Scan / Search state
  const [searchQuery, setSearchQuery] = useState('');
  const [searchResults, setSearchResults] = useState([]);
  const [searching, setSearching] = useState(false);
  const [isCameraActive, setIsCameraActive] = useState(false);
  const [cameraPaused, setCameraPaused] = useState(false);
  const [cameraError, setCameraError] = useState('');
  const [torchSupported, setTorchSupported] = useState(false);
  const [torchOn, setTorchOn] = useState(false);
  const scannerRef = useRef(null);
  const isScanPausedRef = useRef(false);
  const lastScanRef = useRef({ code: '', time: 0 });
  const handleBarcodeScannedRef = useRef(null);

  // Selected Product for Counting
  const [selectedProduct, setSelectedProduct] = useState(null);
  const [physicalQty, setPhysicalQty] = useState(0);
  const [itemNotes, setItemNotes] = useState('');
  const [savingItem, setSavingItem] = useState(false);

  // Unassigned Global Product Prompt
  const [unassignedProductPrompt, setUnassignedProductPrompt] = useState(null);
  const [isAssigning, setIsAssigning] = useState(false);

  // Finish Modal
  const [showFinishModal, setShowFinishModal] = useState(false);
  const [witnessName, setWitnessName] = useState('');
  const [finishNotes, setFinishNotes] = useState('');
  const [finishing, setFinishing] = useState(false);

  // History Detail Modal
  const [detailInspection, setDetailInspection] = useState(null);
  const [loadingDetail, setLoadingDetail] = useState(false);
  const [detailFilter, setDetailFilter] = useState('all'); // 'all' | 'discrepancy' | 'minus' | 'plus' | 'match'
  const [detailSearch, setDetailSearch] = useState('');

  const formatCurrency = (val) => new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 }).format(val || 0);

  // Fetch branches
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

  // Load active sessions and history on mount or branch change
  const fetchInspections = async (branchId = selectedBranchId) => {
    setLoading(true);
    try {
      const q = branchId ? `?branch_id=${branchId}` : '';
      const res = await fetch(`/api/v1/stock-audits${q}`, {
        headers: { 'Authorization': `Bearer ${authToken}` }
      });
      const json = await res.json();
      if (res.ok && json.data) {
        setHistoryList(json.data);
        // Hanya muat sesi DRAFT milik user yang sedang login agar beda user di toko yang sama bisa mulai sidak sendiri
        const myDraftId = json.active_draft_id;
        const current = myDraftId
          ? { id: myDraftId }
          : json.data.find(i => i.status === 'DRAFT' && String(i.auditor_id) === String(user?.id));
        if (current) {
          loadInspectionDetail(current.id);
        } else {
          setActiveInspection(null);
        }
      }
    } catch (err) {
      console.error("Gagal load stock audits", err);
    } finally {
      setLoading(false);
    }
  };

  const loadInspectionDetail = async (id) => {
    try {
      const res = await fetch(`/api/v1/stock-audits/${id}`, {
        headers: { 'Authorization': `Bearer ${authToken}` }
      });
      const json = await res.json();
      if (res.ok && json.data) {
        setActiveInspection(json.data);
      }
    } catch (err) {
      console.error("Gagal load inspection detail", err);
    }
  };

  const fetchRacks = async (branchId = selectedBranchId) => {
    try {
      const q = branchId ? `?branch_id=${branchId}` : '';
      const res = await fetch(`/api/v1/stock-audits/racks${q}`, {
        headers: { 'Authorization': `Bearer ${authToken}` }
      });
      const json = await res.json();
      if (res.ok && json.data) {
        setRacks(json.data);
      }
    } catch (err) {
      console.error("Gagal load racks", err);
    }
  };

  useEffect(() => {
    fetchInspections(selectedBranchId);
    if (selectedBranchId) {
      fetchRacks(selectedBranchId);
    }
  }, [authToken, selectedBranchId]);

  // Handle Search Product
  useEffect(() => {
    if (!searchQuery || searchQuery.trim().length < 2) {
      setSearchResults([]);
      return;
    }

    const timer = setTimeout(async () => {
      setSearching(true);
      try {
        const q = selectedBranchId ? `&branch_id=${selectedBranchId}` : '';
        const res = await fetch(`/api/v1/stock-audits/search-products?query=${encodeURIComponent(searchQuery.trim())}${q}`, {
          headers: { 'Authorization': `Bearer ${authToken}` }
        });
        const json = await res.json();
        if (res.ok && json.data) {
          setSearchResults(json.data);
        }
      } catch (err) {
        console.error("Gagal search products", err);
      } finally {
        setSearching(false);
      }
    }, 250);

    return () => clearTimeout(timer);
  }, [searchQuery, authToken, selectedBranchId]);

  const openHistoryDetail = async (id) => {
    setLoadingDetail(true);
    setDetailFilter('all');
    setDetailSearch('');
    setDetailInspection({ id, _loading: true });
    try {
      const res = await fetch(`/api/v1/stock-audits/${id}`, {
        headers: { 'Authorization': `Bearer ${authToken}` }
      });
      const json = await res.json();
      if (res.ok && json.data) {
        setDetailInspection(json.data);
      } else {
        setDetailInspection(null);
        alert(json.error || 'Gagal memuat detail sidak.');
      }
    } catch (err) {
      console.error("Gagal load history detail", err);
      setDetailInspection(null);
      alert('Terjadi kesalahan jaringan saat memuat detail sidak.');
    } finally {
      setLoadingDetail(false);
    }
  };

  // Continuous Camera Barcode Scanner (Auto-Pause & Auto-Resume)
  useEffect(() => {
    const shouldRunCamera = isCameraActive && activeTab === 'active' && Boolean(activeInspection);
    if (!shouldRunCamera) {
      setTorchSupported(false);
      setTorchOn(false);
      setCameraError('');
      return;
    }

    let cancelled = false;
    const timer = setTimeout(async () => {
      const container = document.getElementById('audit-camera-reader');
      if (!container || cancelled) return;

      setCameraError('');
      setTorchSupported(false);
      setTorchOn(false);

      try {
        const html5QrCode = new Html5Qrcode('audit-camera-reader', {
          formatsToSupport: [
            Html5QrcodeSupportedFormats.EAN_13,
            Html5QrcodeSupportedFormats.EAN_8,
            Html5QrcodeSupportedFormats.UPC_A,
            Html5QrcodeSupportedFormats.UPC_E,
            Html5QrcodeSupportedFormats.CODE_128,
            Html5QrcodeSupportedFormats.CODE_39,
            Html5QrcodeSupportedFormats.ITF,
            Html5QrcodeSupportedFormats.QR_CODE,
          ],
          experimentalFeatures: {
            useBarCodeDetectorIfSupported: true,
          },
          verbose: false,
        });
        scannerRef.current = html5QrCode;

        const baseScanConfig = {
          fps: 20,
          qrbox: (viewfinderWidth, viewfinderHeight) => {
            const width = Math.max(220, Math.min(Math.floor(viewfinderWidth * 0.85), 360));
            const height = Math.max(120, Math.min(Math.floor(viewfinderHeight * 0.52), 180));
            return { width, height };
          },
          disableFlip: false,
        };

        const onScanSuccess = (decodedText) => {
          if (isScanPausedRef.current) return;
          const code = (decodedText || '').trim();
          if (!code) return;

          const now = Date.now();
          if (lastScanRef.current.code === code && now - lastScanRef.current.time < 1200) {
            return;
          }
          lastScanRef.current = { code, time: now };

          // Pause decode loop saja (video tetap hidup agar fokus kamera tidak reset)
          isScanPausedRef.current = true;
          setCameraPaused(true);
          try {
            if (navigator.vibrate) navigator.vibrate(60);
          } catch (_) {}
          try {
            if (scannerRef.current?.getState?.() === 2) {
              scannerRef.current.pause(false);
            }
          } catch (_) {}

          handleBarcodeScannedRef.current?.(code);
        };

        try {
          await html5QrCode.start(
            { facingMode: 'environment' },
            {
              ...baseScanConfig,
              videoConstraints: {
                facingMode: { ideal: 'environment' },
                width: { ideal: 1280 },
                height: { ideal: 720 },
              },
            },
            onScanSuccess,
            () => {}
          );
        } catch (hdErr) {
          // Fallback jika perangkat menolak constraint resolusi HD
          console.warn('Fallback ke konfigurasi kamera standar:', hdErr);
          await html5QrCode.start(
            { facingMode: 'environment' },
            baseScanConfig,
            onScanSuccess,
            () => {}
          );
        }

        if (cancelled) {
          try {
            if (html5QrCode.isScanning) await html5QrCode.stop();
            html5QrCode.clear();
          } catch (_) {}
          return;
        }

        // Aktifkan continuous autofocus jika didukung kamera agar barcode cepat tajam
        try {
          await html5QrCode.applyVideoConstraints?.({
            advanced: [{ focusMode: 'continuous' }],
          });
        } catch (_) {}

        // Cek apakah kamera mendukung lampu flash / torch
        try {
          const capabilities = html5QrCode.getRunningTrackCameraCapabilities?.();
          if (capabilities?.torchFeature?.()?.isSupported?.()) {
            setTorchSupported(true);
          }
        } catch (_) {}
      } catch (e) {
        console.error("Gagal inisialisasi scanner kamera", e);
        if (!cancelled) {
          setCameraError('Gagal membuka kamera. Pastikan izin kamera aktif di browser Anda.');
        }
      }
    }, 150);

    return () => {
      cancelled = true;
      clearTimeout(timer);
      const scanner = scannerRef.current;
      scannerRef.current = null;
      if (scanner) {
        Promise.resolve()
          .then(async () => {
            if (scanner.isScanning) {
              await scanner.stop();
            }
            scanner.clear();
          })
          .catch(() => {});
      }
    };
  }, [isCameraActive, activeTab, activeInspection?.id]);

  // Sinkronkan auto-pause / auto-resume saat modal hitung / konfirmasi terbuka atau ditutup
  useEffect(() => {
    const shouldPause = Boolean(selectedProduct || unassignedProductPrompt || showFinishModal || searching);
    isScanPausedRef.current = shouldPause;
    setCameraPaused(shouldPause);

    const scanner = scannerRef.current;
    if (!scanner || !isCameraActive) return;

    try {
      const state = scanner.getState?.();
      if (shouldPause && state === 2) {
        scanner.pause(false);
      } else if (!shouldPause && state === 3) {
        scanner.resume();
      }
    } catch (_) {}
  }, [selectedProduct, unassignedProductPrompt, showFinishModal, searching, isCameraActive]);

  const toggleTorch = async () => {
    const scanner = scannerRef.current;
    if (!scanner) return;
    try {
      const capabilities = scanner.getRunningTrackCameraCapabilities?.();
      const torchFeature = capabilities?.torchFeature?.();
      if (torchFeature?.isSupported?.()) {
        const nextVal = !torchOn;
        await torchFeature.apply(nextVal);
        setTorchOn(nextVal);
      }
    } catch (e) {
      console.error('Gagal toggle senter', e);
    }
  };

  const handleBarcodeScanned = async (barcode) => {
    setSearching(true);
    try {
      const q = selectedBranchId ? `&branch_id=${selectedBranchId}` : '';
      const res = await fetch(`/api/v1/stock-audits/search-products?query=${encodeURIComponent(barcode)}${q}`, {
        headers: { 'Authorization': `Bearer ${authToken}` }
      });
      const json = await res.json();
      if (res.ok && json.data && json.data.length > 0) {
        const prod = json.data[0];
        handleSelectProduct(prod);
      } else {
        alert(`Barcode/SKU "${barcode}" tidak ditemukan di sistem (tidak ada di cabang maupun katalog global).`);
      }
    } catch (err) {
      console.error("Gagal barcode search", err);
    } finally {
      setSearching(false);
    }
  };
  handleBarcodeScannedRef.current = handleBarcodeScanned;

  const handleSelectProduct = (product) => {
    if (!product.is_assigned_to_branch) {
      setUnassignedProductPrompt(product);
      return;
    }
    openCountModal(product);
  };

  const handleAssignAndCount = async (product) => {
    setIsAssigning(true);
    try {
      const branchId = selectedBranchId || activeInspection?.branch_id || user?.branch_id;
      const res = await fetch('/api/v1/stock-audits/assign-branch-product', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Authorization': `Bearer ${authToken}`
        },
        body: JSON.stringify({
          product_id: product.id,
          branch_id: branchId
        })
      });
      const json = await res.json();
      if (res.ok && json.data) {
        setUnassignedProductPrompt(null);
        openCountModal(json.data);
      } else {
        alert(json.error || json.message || "Gagal menetapkan produk ke cabang.");
      }
    } catch (e) {
      console.error("Gagal assign produk ke cabang", e);
      alert("Terjadi kesalahan jaringan saat menetapkan produk ke cabang.");
    } finally {
      setIsAssigning(false);
    }
  };

  const openCountModal = (product) => {
    setSelectedProduct(product);
    const existing = activeInspection?.items?.find(i => i.product_id === product.id);
    if (existing) {
      setPhysicalQty(parseFloat(existing.physical_quantity) || 0);
      setItemNotes(existing.clarification_notes || '');
    } else {
      setPhysicalQty(parseFloat(product.stock) || 0);
      setItemNotes('');
    }
    setSearchQuery('');
    setSearchResults([]);
  };

  // Create New Inspection
  const handleCreateInspection = async () => {
    setCreating(true);
    try {
      const effectiveBranchId = selectedBranchId || user?.branch_id || (branches[0]?.id);
      const payload = {
        branch_id: effectiveBranchId,
        inspection_mode: newMode,
        target_count: newMode === 'RANDOM_LOTTERY' ? targetCount : null,
        rack_ids: newMode === 'RANDOM_LOTTERY' && selectedRacks.length > 0 ? selectedRacks : null,
        high_risk_only: highRiskOnly,
        notes: newNotes,
      };

      const res = await fetch('/api/v1/stock-audits', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Authorization': `Bearer ${authToken}`
        },
        body: JSON.stringify(payload)
      });
      const json = await res.json();
      if (res.ok && json.data) {
        setActiveInspection(json.data);
        setShowNewModal(false);
        setActiveTab('active');
        fetchInspections(effectiveBranchId);
      } else {
        alert(json.error || 'Gagal membuat sesi sidak.');
      }
    } catch (err) {
      console.error(err);
      alert('Terjadi kesalahan saat membuat sesi sidak.');
    } finally {
      setCreating(false);
    }
  };

  // Submit Physical Count
  const handleSaveItemCount = async () => {
    if (!activeInspection || !selectedProduct) return;
    setSavingItem(true);
    try {
      const payload = {
        product_id: selectedProduct.id,
        physical_quantity: physicalQty,
        rack_id: selectedProduct.rack_id || null,
        notes: itemNotes,
      };

      const res = await fetch(`/api/v1/stock-audits/${activeInspection.id}/items`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Authorization': `Bearer ${authToken}`
        },
        body: JSON.stringify(payload)
      });
      const json = await res.json();
      if (res.ok) {
        setSelectedProduct(null);
        loadInspectionDetail(activeInspection.id);
      } else {
        alert(json.error || 'Gagal menyimpan hitungan.');
      }
    } catch (err) {
      console.error(err);
      alert('Terjadi kesalahan saat mencatat hitungan.');
    } finally {
      setSavingItem(false);
    }
  };

  // Delete Item
  const handleDeleteItem = async (itemId) => {
    if (!window.confirm('Hapus produk ini dari daftar sidak?')) return;
    try {
      const res = await fetch(`/api/v1/stock-audits/${activeInspection.id}/items/${itemId}`, {
        method: 'DELETE',
        headers: { 'Authorization': `Bearer ${authToken}` }
      });
      if (res.ok) {
        loadInspectionDetail(activeInspection.id);
      }
    } catch (err) {
      console.error(err);
    }
  };

  // Finish Inspection Action
  const handleFinishInspection = async (action) => {
    if (!activeInspection) return;
    setFinishing(true);
    try {
      const payload = {
        action: action,
        acknowledged_by: witnessName,
        notes: finishNotes,
      };

      const res = await fetch(`/api/v1/stock-audits/${activeInspection.id}/finish`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Authorization': `Bearer ${authToken}`
        },
        body: JSON.stringify(payload)
      });
      const json = await res.json();
      if (res.ok) {
        alert(json.message);
        setShowFinishModal(false);
        setActiveInspection(null);
        fetchInspections(selectedBranchId);
        setActiveTab('history');
      } else {
        alert(json.error || 'Gagal menyelesaikan sidak.');
      }
    } catch (err) {
      console.error(err);
      alert('Terjadi kesalahan saat menyelesaikan sidak.');
    } finally {
      setFinishing(false);
    }
  };

  // Apply Adjustment from History
  const handleApplyAdjustmentFromHistory = async (id) => {
    if (!window.confirm('Terapkan koreksi stok sekarang? Stok sistem akan langsung disesuaikan dengan hasil sidak.')) return;
    try {
      const res = await fetch(`/api/v1/stock-audits/${id}/adjust`, {
        method: 'POST',
        headers: { 'Authorization': `Bearer ${authToken}` }
      });
      const json = await res.json();
      if (res.ok) {
        alert(json.message);
        fetchInspections(selectedBranchId);
        if (detailInspection && detailInspection.id === id) {
          openHistoryDetail(id);
        }
      } else {
        alert(json.error || 'Gagal menerapkan penyesuaian stok.');
      }
    } catch (err) {
      console.error(err);
    }
  };

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '1.25rem', animation: 'fadeIn 0.3s ease-out' }}>
      
      {/* Top Title Header */}
      <div>
        <div style={{ fontSize: '0.8rem', color: 'var(--text-muted)', textTransform: 'uppercase', letterSpacing: '0.5px', fontWeight: 600 }}>
          Internal Audit & Kontrol Stok
        </div>
        <h2 style={{ fontSize: '1.4rem', fontWeight: 800, margin: 0, color: 'var(--text-main)', display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
          <ClipboardCheck size={26} color="#f59e0b" />
          Sidak Audit Stok
        </h2>
      </div>

      {/* Branch Selector for Admin */}
      {showBranchSelector && (
        <div style={{ 
          background: 'var(--bg-card)', 
          border: '1px solid var(--border-light)', 
          padding: '0.75rem 1rem', 
          borderRadius: '16px', 
          display: 'flex', 
          alignItems: 'center', 
          gap: '0.75rem' 
        }}>
          <Store size={18} color="#f59e0b" />
          <div style={{ flex: 1 }}>
            <div style={{ fontSize: '0.7rem', color: 'var(--text-muted)', fontWeight: 600 }}>PILIH CABANG AUDIT</div>
            <select 
              value={selectedBranchId} 
              onChange={(e) => setSelectedBranchId(e.target.value)}
              style={{ 
                width: '100%', 
                cursor: 'pointer', 
                border: 'none', 
                background: 'transparent', 
                color: 'var(--text-main)', 
                fontWeight: 700, 
                fontSize: '0.9rem', 
                outline: 'none',
                marginTop: '2px'
              }}
            >
              <option value="" style={{ background: 'var(--bg-dark)', color: 'var(--text-main)' }}>-- Semua Cabang --</option>
              {branches.map(b => (
                <option key={b.id} value={b.id} style={{ background: 'var(--bg-dark)', color: 'var(--text-main)' }}>{b.name}</option>
              ))}
            </select>
          </div>
        </div>
      )}

      {/* Segmented Control Tabs */}
      <div className="segmented-control">
        <button
          className={activeTab === 'active' ? 'active' : ''}
          onClick={() => setActiveTab('active')}
        >
          Sidak Aktif
        </button>
        <button
          className={activeTab === 'history' ? 'active' : ''}
          onClick={() => setActiveTab('history')}
        >
          Riwayat ({historyList.length})
        </button>
      </div>

      {/* TAB 1: ACTIVE AUDIT */}
      {activeTab === 'active' && (
        <>
          {!activeInspection ? (
            /* No Active Session Card */
            <div className="pwa-card" style={{ 
              textAlign: 'center', 
              padding: '2.5rem 1.5rem',
              display: 'flex',
              flexDirection: 'column',
              alignItems: 'center',
              gap: '1.25rem'
            }}>
              <div style={{ width: 68, height: 68, borderRadius: '50%', background: 'rgba(245, 158, 11, 0.15)', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
                <ClipboardCheck size={36} color="#f59e0b" />
              </div>
              <div>
                <h3 style={{ fontSize: '1.25rem', fontWeight: 800, margin: '0 0 0.5rem 0', color: 'var(--text-main)' }}>
                  Tidak Ada Sidak yang Sedang Berjalan
                </h3>
                <p style={{ color: 'var(--text-muted)', fontSize: '0.875rem', maxWidth: '380px', margin: '0 auto', lineHeight: 1.5 }}>
                  Mulai inspeksi mendadak sekarang. Anda bisa memilih mode <b>Scan Bebas (Spot Check)</b> atau <b>Undian Acak Sistem</b>.
                </p>
              </div>

              <button
                onClick={() => setShowNewModal(true)}
                style={{
                  background: 'linear-gradient(135deg, #f59e0b, #d97706)',
                  color: '#000',
                  border: 'none',
                  borderRadius: '12px',
                  padding: '14px 24px',
                  fontSize: '0.95rem',
                  fontWeight: 800,
                  cursor: 'pointer',
                  display: 'flex',
                  alignItems: 'center',
                  gap: '0.5rem',
                  boxShadow: '0 4px 16px rgba(245, 158, 11, 0.35)'
                }}
              >
                <Play size={18} fill="#000" />
                Mulai Sidak Baru Sekarang
              </button>
            </div>
          ) : (
            /* Active Session In Progress */
            <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
              
              {/* Header Box: Session Info & Summary Badges */}
              <div className="pwa-card" style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', flexWrap: 'wrap', gap: '0.5rem' }}>
                  <div>
                    <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)', fontWeight: 600 }}>NOMOR SIDAK</div>
                    <div style={{ fontSize: '1.2rem', fontWeight: 800, color: '#f59e0b', fontFamily: 'monospace' }}>
                      {activeInspection.audit_number}
                    </div>
                    <div style={{ fontSize: '0.73rem', color: 'var(--text-muted)', marginTop: '2px', display: 'flex', alignItems: 'center', gap: '4px' }}>
                      <User size={12} />
                      <span>Auditor: <strong style={{ color: 'var(--text-main)' }}>{activeInspection.auditor?.name || user?.name || '-'}</strong></span>
                    </div>
                  </div>

                  <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                    <span style={{ 
                      fontSize: '0.75rem', 
                      fontWeight: 700, 
                      padding: '4px 10px', 
                      borderRadius: '8px', 
                      background: activeInspection.inspection_mode === 'FREE_SCAN' ? 'rgba(59, 130, 246, 0.15)' : 'rgba(245, 158, 11, 0.15)',
                      color: activeInspection.inspection_mode === 'FREE_SCAN' ? '#3b82f6' : '#d97706'
                    }}>
                      {activeInspection.inspection_mode === 'FREE_SCAN' ? '⚡ Scan Bebas' : '🎲 Undian Acak'}
                    </span>

                    <button
                      onClick={() => setShowFinishModal(true)}
                      style={{
                        background: '#10b981',
                        color: '#fff',
                        border: 'none',
                        borderRadius: '8px',
                        padding: '8px 14px',
                        fontSize: '0.8rem',
                        fontWeight: 700,
                        cursor: 'pointer',
                        display: 'flex',
                        alignItems: 'center',
                        gap: '4px',
                        boxShadow: '0 2px 8px rgba(16, 185, 129, 0.3)'
                      }}
                    >
                      <Check size={16} />
                      Selesaikan
                    </button>
                  </div>
                </div>

                {/* 4 Mini Cards Summary */}
                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(130px, 1fr))', gap: '0.75rem' }}>
                  <div style={{ background: 'rgba(128,128,128,0.06)', padding: '10px 12px', borderRadius: '12px', border: '1px solid var(--border-light)' }}>
                    <div style={{ fontSize: '0.7rem', color: 'var(--text-muted)', textTransform: 'uppercase', fontWeight: 600 }}>Item Dicek</div>
                    <div style={{ fontSize: '1.25rem', fontWeight: 800, color: 'var(--text-main)', marginTop: '2px' }}>
                      {activeInspection.total_items_checked || 0}
                    </div>
                  </div>

                  <div style={{ background: 'rgba(128,128,128,0.06)', padding: '10px 12px', borderRadius: '12px', border: '1px solid var(--border-light)' }}>
                    <div style={{ fontSize: '0.7rem', color: 'var(--text-muted)', textTransform: 'uppercase', fontWeight: 600 }}>Item Selisih</div>
                    <div style={{ 
                      fontSize: '1.25rem', 
                      fontWeight: 800, 
                      color: (activeInspection.total_items_discrepancy || 0) > 0 ? '#ef4444' : '#10b981', 
                      marginTop: '2px' 
                    }}>
                      {activeInspection.total_items_discrepancy || 0}
                    </div>
                  </div>

                  <div style={{ background: 'rgba(239, 68, 68, 0.08)', padding: '10px 12px', borderRadius: '12px', border: '1px solid rgba(239, 68, 68, 0.2)' }}>
                    <div style={{ fontSize: '0.7rem', color: '#ef4444', textTransform: 'uppercase', fontWeight: 600 }}>Kerugian (Minus)</div>
                    <div style={{ fontSize: '1.05rem', fontWeight: 800, color: '#ef4444', marginTop: '2px' }}>
                      -{formatCurrency(activeInspection.total_loss_nominal || 0)}
                    </div>
                  </div>

                  <div style={{ background: 'rgba(59, 130, 246, 0.08)', padding: '10px 12px', borderRadius: '12px', border: '1px solid rgba(59, 130, 246, 0.2)' }}>
                    <div style={{ fontSize: '0.7rem', color: '#3b82f6', textTransform: 'uppercase', fontWeight: 600 }}>Lebih (Plus)</div>
                    <div style={{ fontSize: '1.05rem', fontWeight: 800, color: '#3b82f6', marginTop: '2px' }}>
                      +{formatCurrency(activeInspection.total_gain_nominal || 0)}
                    </div>
                  </div>
                </div>
              </div>

              {/* Barcode Search Bar & Camera Trigger */}
              <div className="pwa-card" style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem' }}>
                <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                  <div style={{ position: 'relative', flex: 1 }}>
                    <input
                      type="text"
                      placeholder="Scan Barcode / SKU / Ketik Nama..."
                      value={searchQuery}
                      onChange={(e) => setSearchQuery(e.target.value)}
                      onKeyDown={(e) => {
                        if (e.key === 'Enter' && searchQuery.trim()) {
                          handleBarcodeScanned(searchQuery.trim());
                        }
                      }}
                      style={{
                        width: '100%',
                        padding: '12px 14px 12px 38px',
                        borderRadius: '12px',
                        border: '1px solid var(--border-light)',
                        background: 'rgba(128, 128, 128, 0.06)',
                        color: 'var(--text-main)',
                        fontSize: '0.95rem',
                        outline: 'none',
                        boxSizing: 'border-box'
                      }}
                    />
                    <Search size={18} color="var(--text-muted)" style={{ position: 'absolute', left: 12, top: '50%', transform: 'translateY(-50%)' }} />
                    {searchQuery && (
                      <X 
                        size={16} 
                        color="var(--text-muted)" 
                        onClick={() => { setSearchQuery(''); setSearchResults([]); }}
                        style={{ position: 'absolute', right: 12, top: '50%', transform: 'translateY(-50%)', cursor: 'pointer' }} 
                      />
                    )}
                  </div>

                  {/* Camera Scanner Toggle */}
                  <button
                    onClick={() => setIsCameraActive(prev => !prev)}
                    style={{
                      padding: '12px 14px',
                      borderRadius: '12px',
                      border: 'none',
                      background: isCameraActive ? '#ef4444' : '#6366f1',
                      color: '#fff',
                      cursor: 'pointer',
                      display: 'flex',
                      alignItems: 'center',
                      justifyContent: 'center',
                      boxShadow: '0 2px 8px rgba(99, 102, 241, 0.3)'
                    }}
                    title="Buka Kamera Barcode"
                  >
                    <Camera size={20} />
                  </button>
                </div>

                {/* Camera View Box (Continuous Auto-Pause / Auto-Resume) */}
                {isCameraActive && (
                  <div style={{ border: `2px dashed ${cameraPaused ? '#f59e0b' : '#6366f1'}`, borderRadius: '14px', padding: '0.75rem', background: 'rgba(0,0,0,0.04)' }}>
                    <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.5rem', gap: '0.5rem', flexWrap: 'wrap' }}>
                      <div style={{ display: 'flex', alignItems: 'center', gap: '6px' }}>
                        <span style={{
                          width: 8,
                          height: 8,
                          borderRadius: '50%',
                          background: cameraPaused ? '#f59e0b' : '#10b981',
                          display: 'inline-block'
                        }} />
                        <span style={{ fontSize: '0.78rem', fontWeight: 700, color: cameraPaused ? '#d97706' : '#6366f1' }}>
                          {cameraPaused ? 'Kamera dijeda (lanjut otomatis setelah simpan)' : 'Mode Scan Berkelanjutan — Arahkan ke Barcode'}
                        </span>
                      </div>
                      <div style={{ display: 'flex', alignItems: 'center', gap: '6px' }}>
                        {torchSupported && (
                          <button
                            type="button"
                            onClick={toggleTorch}
                            style={{
                              background: torchOn ? '#f59e0b' : 'rgba(128,128,128,0.15)',
                              color: torchOn ? '#000' : 'var(--text-main)',
                              border: 'none',
                              borderRadius: '8px',
                              padding: '5px 8px',
                              fontSize: '0.72rem',
                              fontWeight: 700,
                              cursor: 'pointer',
                              display: 'flex',
                              alignItems: 'center',
                              gap: '4px'
                            }}
                            title="Lampu Senter"
                          >
                            {torchOn ? <Zap size={14} /> : <ZapOff size={14} />}
                            {torchOn ? 'Nyala' : 'Senter'}
                          </button>
                        )}
                        <button
                          type="button"
                          onClick={() => setIsCameraActive(false)}
                          style={{
                            background: 'rgba(239, 68, 68, 0.12)',
                            color: '#ef4444',
                            border: 'none',
                            borderRadius: '8px',
                            padding: '5px 8px',
                            fontSize: '0.72rem',
                            fontWeight: 700,
                            cursor: 'pointer',
                            display: 'flex',
                            alignItems: 'center',
                            gap: '3px'
                          }}
                        >
                          <X size={14} /> Tutup
                        </button>
                      </div>
                    </div>
                    {cameraError ? (
                      <div style={{ padding: '1rem', borderRadius: '10px', background: 'rgba(239, 68, 68, 0.1)', color: '#ef4444', fontSize: '0.8rem', textAlign: 'center', fontWeight: 600 }}>
                        {cameraError}
                      </div>
                    ) : (
                      <div id="audit-camera-reader" style={{ width: '100%', borderRadius: '10px', overflow: 'hidden', opacity: cameraPaused ? 0.55 : 1, transition: 'opacity 0.2s' }}></div>
                    )}
                  </div>
                )}

                {/* Search Results Dropdown */}
                {searchResults.length > 0 && (
                  <div style={{ 
                    maxHeight: '240px', 
                    overflowY: 'auto', 
                    background: 'var(--bg-card)', 
                    borderRadius: '12px', 
                    border: '1px solid var(--border-light)',
                    boxShadow: '0 10px 25px rgba(0,0,0,0.15)',
                    display: 'flex',
                    flexDirection: 'column'
                  }}>
                    {searchResults.map(p => (
                      <div
                        key={p.id}
                        onClick={() => handleSelectProduct(p)}
                        style={{
                          padding: '12px 14px',
                          borderBottom: '1px solid var(--border-light)',
                          cursor: 'pointer',
                          display: 'flex',
                          justifyContent: 'space-between',
                          alignItems: 'center',
                          gap: '0.5rem',
                          background: !p.is_assigned_to_branch ? 'rgba(245, 158, 11, 0.04)' : 'transparent'
                        }}
                      >
                        <div>
                          <div style={{ fontWeight: 700, fontSize: '0.875rem', color: 'var(--text-main)', display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: '4px' }}>
                            <span>{p.name}</span>
                            {!p.is_assigned_to_branch && (
                              <span style={{ background: '#fef3c7', color: '#b45309', border: '1px solid #fde68a', fontSize: '0.65rem', padding: '1px 6px', borderRadius: '4px', fontWeight: 700 }}>
                                Belum Ada di Cabang
                              </span>
                            )}
                          </div>
                          <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)', fontFamily: 'monospace', marginTop: '2px' }}>
                            {p.barcode || p.sku} &bull; Rak: {p.racks}
                          </div>
                        </div>
                        <div style={{ textAlign: 'right' }}>
                          <div style={{ fontSize: '0.85rem', fontWeight: 800, color: p.is_assigned_to_branch ? '#38bdf8' : '#f59e0b' }}>
                            {p.is_assigned_to_branch ? `Sistem: ${p.stock} ${p.unit}` : 'Belum Ditetapkan'}
                          </div>
                          <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)' }}>
                            HPP: {formatCurrency(p.cost_price)}
                          </div>
                        </div>
                      </div>
                    ))}
                  </div>
                )}
              </div>

              {/* List of Audited Items in this Session */}
              <div style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem' }}>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                  <div style={{ fontSize: '0.9rem', fontWeight: 800, color: 'var(--text-main)' }}>
                    Daftar Produk Diperiksa ({activeInspection.items?.length || 0})
                  </div>
                </div>

                {(!activeInspection.items || activeInspection.items.length === 0) ? (
                  <div className="pwa-card" style={{ 
                    padding: '2.5rem 1.5rem', 
                    textAlign: 'center', 
                    color: 'var(--text-muted)',
                    fontSize: '0.875rem',
                    border: '1px dashed var(--border-light)'
                  }}>
                    Belum ada barang yang dihitung. Scan barcode produk di rak untuk mulai mencatat.
                  </div>
                ) : (
                  activeInspection.items.map((it, idx) => {
                    const isMinus = parseFloat(it.discrepancy_quantity) < 0;
                    const isPlus = parseFloat(it.discrepancy_quantity) > 0;

                    return (
                      <div
                        key={it.id}
                        className="pwa-card"
                        style={{
                          padding: '12px 14px',
                          display: 'flex',
                          flexDirection: 'column',
                          gap: '0.5rem',
                          borderLeft: `4px solid ${isMinus ? '#ef4444' : isPlus ? '#3b82f6' : '#10b981'}`
                        }}
                      >
                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: '0.5rem' }}>
                          <div style={{ flex: 1 }}>
                            <div style={{ fontWeight: 800, fontSize: '0.9rem', color: 'var(--text-main)' }}>
                              {idx + 1}. {it.product?.name || 'Produk'}
                            </div>
                            <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)', fontFamily: 'monospace', marginTop: '2px' }}>
                              {it.product?.barcode || it.product?.sku} {it.rack ? `• Rak: ${it.rack.rack_name}` : ''}
                            </div>
                          </div>

                          <div style={{ display: 'flex', alignItems: 'center', gap: '4px' }}>
                            <button
                              type="button"
                              onClick={() => {
                                const prod = it.product;
                                if (prod) {
                                  openCountModal({
                                    ...prod,
                                    stock: it.system_quantity,
                                    unit: prod.unit_of_measure || 'pcs'
                                  });
                                }
                              }}
                              style={{ 
                                background: 'rgba(99, 102, 241, 0.12)', 
                                border: 'none', 
                                color: '#6366f1', 
                                cursor: 'pointer', 
                                padding: '4px 8px', 
                                borderRadius: '6px',
                                display: 'flex',
                                alignItems: 'center',
                                gap: '3px',
                                fontSize: '0.73rem',
                                fontWeight: 700
                              }}
                              title="Ubah / Revisi Qty Fisik"
                            >
                              <Edit size={13} /> Ubah
                            </button>

                            <button
                              type="button"
                              onClick={() => handleDeleteItem(it.id)}
                              style={{ background: 'transparent', border: 'none', color: '#ef4444', cursor: 'pointer', padding: '4px' }}
                              title="Hapus"
                            >
                              <Trash2 size={16} />
                            </button>
                          </div>
                        </div>

                        {/* Counts Comparison Row */}
                        <div style={{ 
                          display: 'flex', 
                          justifyContent: 'space-between', 
                          alignItems: 'center', 
                          background: 'rgba(128,128,128,0.06)', 
                          padding: '8px 12px', 
                          borderRadius: '8px' 
                        }}>
                          <div>
                            <span style={{ fontSize: '0.7rem', color: 'var(--text-muted)' }}>Sistem: </span>
                            <span style={{ fontSize: '0.85rem', fontWeight: 700, color: 'var(--text-main)' }}>{it.system_quantity}</span>
                            {parseFloat(it.delta_sales_quantity) !== 0 && (
                              <span style={{ fontSize: '0.75rem', color: 'var(--text-muted)', marginLeft: '4px' }}>
                                ({parseFloat(it.delta_sales_quantity) > 0 ? '+' : ''}{it.delta_sales_quantity} kasir)
                              </span>
                            )}
                          </div>

                          <div>
                            <span style={{ fontSize: '0.7rem', color: 'var(--text-muted)' }}>Fisik: </span>
                            <span style={{ fontSize: '0.95rem', fontWeight: 800, color: '#f59e0b' }}>{it.physical_quantity}</span>
                          </div>

                          <div style={{ textAlign: 'right' }}>
                            <span style={{ 
                              fontSize: '0.8rem', 
                              fontWeight: 800, 
                              padding: '2px 8px', 
                              borderRadius: '6px',
                              background: isMinus ? 'rgba(239, 68, 68, 0.15)' : isPlus ? 'rgba(59, 130, 246, 0.15)' : 'rgba(16, 185, 129, 0.15)',
                              color: isMinus ? '#ef4444' : isPlus ? '#3b82f6' : '#10b981'
                            }}>
                              {isMinus ? `${it.discrepancy_quantity} pcs` : isPlus ? `+${it.discrepancy_quantity} pcs` : 'Cocok'}
                            </span>
                          </div>
                        </div>

                        {/* Nominal Difference & Clarification */}
                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', fontSize: '0.75rem' }}>
                          <span style={{ color: 'var(--text-muted)' }}>
                            HPP: {formatCurrency(it.unit_cost)}
                          </span>
                          <span style={{ fontWeight: 800, color: isMinus ? '#ef4444' : isPlus ? '#3b82f6' : '#10b981' }}>
                            Selisih: {isMinus ? `-${formatCurrency(Math.abs(it.discrepancy_cost))}` : isPlus ? `+${formatCurrency(it.discrepancy_cost)}` : 'Rp 0'}
                          </span>
                        </div>

                        {it.clarification_notes && (
                          <div style={{ fontSize: '0.75rem', color: 'var(--text-main)', background: 'rgba(128,128,128,0.08)', padding: '6px 10px', borderRadius: '6px' }}>
                            💬 {it.clarification_notes}
                          </div>
                        )}
                      </div>
                    );
                  })
                )}
              </div>
            </div>
          )}
        </>
      )}

      {/* TAB 2: HISTORY */}
      {activeTab === 'history' && (
        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem' }}>
          {historyList.length === 0 ? (
            <div className="pwa-card" style={{ 
              padding: '2.5rem 1.5rem', 
              textAlign: 'center', 
              color: 'var(--text-muted)' 
            }}>
              Belum ada riwayat sidak audit stok di cabang ini.
            </div>
          ) : (
            historyList.map(h => (
              <div
                key={h.id}
                className="pwa-card"
                style={{
                  padding: '14px',
                  display: 'flex',
                  flexDirection: 'column',
                  gap: '0.75rem'
                }}
              >
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', flexWrap: 'wrap', gap: '0.5rem' }}>
                  <div>
                    <div style={{ fontSize: '1rem', fontWeight: 800, color: 'var(--text-main)', fontFamily: 'monospace' }}>
                      {h.audit_number}
                    </div>
                    <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)', marginTop: '2px' }}>
                      {h.branch?.name && <span style={{ color: '#f59e0b', fontWeight: 700, marginRight: '4px' }}>[{h.branch.name}]</span>}
                      Tgl: {h.inspection_date} &bull; Auditor: {h.auditor?.name || '-'}
                    </div>
                  </div>

                  <div>
                    {h.status === 'DRAFT' && (
                      <span style={{ fontSize: '0.75rem', fontWeight: 700, padding: '3px 8px', borderRadius: '6px', background: 'rgba(245, 158, 11, 0.15)', color: '#d97706' }}>
                        Sedang Berjalan
                      </span>
                    )}
                    {h.status === 'INVESTIGATION_PENDING' && (
                      <span style={{ fontSize: '0.75rem', fontWeight: 700, padding: '3px 8px', borderRadius: '6px', background: 'rgba(56, 189, 248, 0.15)', color: '#0284c7' }}>
                        Menunggu Investigasi
                      </span>
                    )}
                    {h.status === 'ADJUSTED' && (
                      <span style={{ fontSize: '0.75rem', fontWeight: 700, padding: '3px 8px', borderRadius: '6px', background: 'rgba(16, 185, 129, 0.15)', color: '#10b981' }}>
                        Stok Disesuaikan
                      </span>
                    )}
                    {h.status === 'CLOSED' && (
                      <span style={{ fontSize: '0.75rem', fontWeight: 700, padding: '3px 8px', borderRadius: '6px', background: 'rgba(148, 163, 184, 0.15)', color: '#64748b' }}>
                        Ditutup
                      </span>
                    )}
                  </div>
                </div>

                <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '0.8rem', color: 'var(--text-muted)' }}>
                  <div>
                    Item: <strong style={{ color: 'var(--text-main)' }}>{h.total_items_checked}</strong>
                  </div>
                  <div>
                    Selisih: <strong style={{ color: h.total_items_discrepancy > 0 ? '#ef4444' : '#10b981' }}>{h.total_items_discrepancy} item</strong>
                  </div>
                  <div>
                    Minus: <strong style={{ color: '#ef4444' }}>-{formatCurrency(h.total_loss_nominal)}</strong>
                  </div>
                </div>

                {/* Action Buttons in History Card */}
                <div style={{ display: 'flex', gap: '0.5rem', justifyContent: 'flex-end', flexWrap: 'wrap', paddingTop: '0.5rem', borderTop: '1px solid var(--border-light)' }}>
                  <button
                    type="button"
                    onClick={() => openHistoryDetail(h.id)}
                    style={{
                      background: 'rgba(99, 102, 241, 0.12)',
                      color: '#6366f1',
                      border: '1px solid rgba(99, 102, 241, 0.25)',
                      padding: '8px 14px',
                      borderRadius: '8px',
                      fontSize: '0.75rem',
                      fontWeight: 700,
                      cursor: 'pointer',
                      display: 'flex',
                      alignItems: 'center',
                      gap: '4px'
                    }}
                  >
                    <Eye size={14} /> Lihat Detail
                  </button>

                  {h.status === 'DRAFT' && String(h.auditor_id) === String(user?.id) && (
                    <button
                      type="button"
                      onClick={() => {
                        loadInspectionDetail(h.id);
                        setActiveTab('active');
                      }}
                      style={{
                        background: '#f59e0b',
                        color: '#000',
                        border: 'none',
                        padding: '8px 14px',
                        borderRadius: '8px',
                        fontSize: '0.75rem',
                        fontWeight: 800,
                        cursor: 'pointer',
                        display: 'flex',
                        alignItems: 'center',
                        gap: '4px'
                      }}
                    >
                      <Play size={14} fill="#000" /> Lanjutkan
                    </button>
                  )}

                  <a
                    href={`/stock-audits/${h.id}/print-bap`}
                    target="_blank"
                    rel="noreferrer"
                    style={{
                      background: 'rgba(128,128,128,0.1)',
                      color: 'var(--text-main)',
                      padding: '8px 14px',
                      borderRadius: '8px',
                      fontSize: '0.75rem',
                      fontWeight: 700,
                      textDecoration: 'none',
                      display: 'flex',
                      alignItems: 'center',
                      gap: '4px'
                    }}
                  >
                    <Printer size={14} /> Cetak BAP
                  </a>

                  {h.status === 'INVESTIGATION_PENDING' && h.total_items_discrepancy > 0 && (
                    <button
                      onClick={() => handleApplyAdjustmentFromHistory(h.id)}
                      style={{
                        background: '#10b981',
                        color: '#fff',
                        border: 'none',
                        padding: '8px 14px',
                        borderRadius: '8px',
                        fontSize: '0.75rem',
                        fontWeight: 700,
                        cursor: 'pointer',
                        display: 'flex',
                        alignItems: 'center',
                        gap: '4px'
                      }}
                    >
                      <Check size={14} /> Terapkan Koreksi
                    </button>
                  )}
                </div>
              </div>
            ))
          )}
        </div>
      )}

      {/* MODAL 1: START NEW AUDIT */}
      {showNewModal && (
        <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.6)', backdropFilter: 'blur(6px)', zIndex: 99999, display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '1rem' }}>
          <div className="pwa-card" style={{ width: '100%', maxWidth: '440px', padding: '1.5rem', display: 'flex', flexDirection: 'column', gap: '1.25rem', boxShadow: '0 20px 40px rgba(0,0,0,0.3)' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
              <h3 style={{ margin: 0, fontSize: '1.2rem', fontWeight: 800, color: 'var(--text-main)' }}>
                Mulai Sesi Sidak Baru
              </h3>
              <X size={20} color="var(--text-muted)" style={{ cursor: 'pointer' }} onClick={() => setShowNewModal(false)} />
            </div>

            {/* Mode Selector */}
            <div>
              <div style={{ fontSize: '0.8rem', fontWeight: 700, color: 'var(--text-muted)', marginBottom: '0.5rem' }}>
                PILIH METODE PEMERIKSAAN
              </div>
              <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '0.5rem' }}>
                <div
                  onClick={() => setNewMode('FREE_SCAN')}
                  style={{
                    border: `2px solid ${newMode === 'FREE_SCAN' ? '#f59e0b' : 'var(--border-light)'}`,
                    borderRadius: '12px',
                    padding: '14px 10px',
                    cursor: 'pointer',
                    background: newMode === 'FREE_SCAN' ? 'rgba(245, 158, 11, 0.12)' : 'rgba(128,128,128,0.04)',
                    textAlign: 'center',
                    transition: 'all 0.2s'
                  }}
                >
                  <Barcode size={24} color={newMode === 'FREE_SCAN' ? '#f59e0b' : 'var(--text-muted)'} style={{ margin: '0 auto 6px' }} />
                  <div style={{ fontWeight: 800, fontSize: '0.875rem', color: newMode === 'FREE_SCAN' ? '#f59e0b' : 'var(--text-main)' }}>
                    Scan Bebas
                  </div>
                  <div style={{ fontSize: '0.7rem', color: 'var(--text-muted)', marginTop: '2px' }}>
                    Keliling rak & bebas scan barang
                  </div>
                </div>

                <div
                  onClick={() => setNewMode('RANDOM_LOTTERY')}
                  style={{
                    border: `2px solid ${newMode === 'RANDOM_LOTTERY' ? '#f59e0b' : 'var(--border-light)'}`,
                    borderRadius: '12px',
                    padding: '14px 10px',
                    cursor: 'pointer',
                    background: newMode === 'RANDOM_LOTTERY' ? 'rgba(245, 158, 11, 0.12)' : 'rgba(128,128,128,0.04)',
                    textAlign: 'center',
                    transition: 'all 0.2s'
                  }}
                >
                  <Sparkles size={24} color={newMode === 'RANDOM_LOTTERY' ? '#f59e0b' : 'var(--text-muted)'} style={{ margin: '0 auto 6px' }} />
                  <div style={{ fontWeight: 800, fontSize: '0.875rem', color: newMode === 'RANDOM_LOTTERY' ? '#f59e0b' : 'var(--text-main)' }}>
                    Undian Acak
                  </div>
                  <div style={{ fontSize: '0.7rem', color: 'var(--text-muted)', marginTop: '2px' }}>
                    Sistem acak N barang otomatis
                  </div>
                </div>
              </div>
            </div>

            {/* Random Lottery Options */}
            {newMode === 'RANDOM_LOTTERY' && (
              <div style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem', background: 'rgba(128,128,128,0.06)', padding: '12px', borderRadius: '12px' }}>
                <div>
                  <label style={{ fontSize: '0.8rem', fontWeight: 700, color: 'var(--text-muted)' }}>Jumlah Item Diacak</label>
                  <div style={{ display: 'flex', gap: '0.5rem', marginTop: '6px' }}>
                    {[10, 20, 30, 50].map(cnt => (
                      <button
                        key={cnt}
                        type="button"
                        onClick={() => setTargetCount(cnt)}
                        style={{
                          flex: 1,
                          padding: '8px',
                          borderRadius: '8px',
                          border: `1px solid ${targetCount === cnt ? '#f59e0b' : 'var(--border-light)'}`,
                          background: targetCount === cnt ? '#f59e0b' : 'rgba(128,128,128,0.04)',
                          color: targetCount === cnt ? '#000' : 'var(--text-main)',
                          fontWeight: 700,
                          cursor: 'pointer'
                        }}
                      >
                        {cnt} Item
                      </button>
                    ))}
                  </div>
                </div>

                {racks.length > 0 && (
                  <div>
                    <label style={{ fontSize: '0.8rem', fontWeight: 700, color: 'var(--text-muted)' }}>Batasi ke Rak Tertentu (Opsional)</label>
                    <select
                      onChange={(e) => {
                        const val = e.target.value;
                        if (!val) {
                          setSelectedRacks([]);
                        } else {
                          setSelectedRacks([val]);
                        }
                      }}
                      style={{
                        width: '100%',
                        padding: '10px 12px',
                        borderRadius: '10px',
                        border: '1px solid var(--border-light)',
                        background: 'var(--bg-card)',
                        color: 'var(--text-main)',
                        marginTop: '4px',
                        fontSize: '0.85rem'
                      }}
                    >
                      <option value="">-- Seluruh Rak di Toko --</option>
                      {racks.map(r => (
                        <option key={r.id} value={r.id}>{r.rack_name} ({r.rack_code})</option>
                      ))}
                    </select>
                  </div>
                )}

                <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', cursor: 'pointer' }} onClick={() => setHighRiskOnly(p => !p)}>
                  <input type="checkbox" checked={highRiskOnly} onChange={() => {}} />
                  <span style={{ fontSize: '0.8rem', color: 'var(--text-main)', fontWeight: 600 }}>Prioritaskan Produk Bernilai Tinggi (High Risk / Kategori A)</span>
                </div>
              </div>
            )}

            <div>
              <label style={{ fontSize: '0.8rem', fontWeight: 700, color: 'var(--text-muted)' }}>Catatan Sidak (Opsional)</label>
              <input
                type="text"
                placeholder="Contoh: Sidak shift pagi / audit rutin"
                value={newNotes}
                onChange={(e) => setNewNotes(e.target.value)}
                style={{
                  width: '100%',
                  padding: '10px 12px',
                  borderRadius: '10px',
                  border: '1px solid var(--border-light)',
                  background: 'rgba(128,128,128,0.06)',
                  color: 'var(--text-main)',
                  marginTop: '4px',
                  fontSize: '0.85rem',
                  boxSizing: 'border-box'
                }}
              />
            </div>

            <div style={{ display: 'flex', gap: '0.75rem', justifyContent: 'flex-end', marginTop: '0.5rem' }}>
              <button
                type="button"
                onClick={() => setShowNewModal(false)}
                style={{ padding: '10px 18px', borderRadius: '10px', border: '1px solid var(--border-light)', background: 'transparent', color: 'var(--text-muted)', fontWeight: 700, cursor: 'pointer' }}
              >
                Batal
              </button>
              <button
                type="button"
                disabled={creating}
                onClick={handleCreateInspection}
                style={{ padding: '10px 22px', borderRadius: '10px', border: 'none', background: '#f59e0b', color: '#000', fontWeight: 800, cursor: 'pointer', display: 'flex', alignItems: 'center', gap: '6px' }}
              >
                {creating ? 'Memproses...' : 'Mulai Sekarang'}
              </button>
            </div>
          </div>
        </div>
      )}

      {/* MODAL 2: INPUT PHYSICAL COUNT */}
      {selectedProduct && (
        <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.65)', backdropFilter: 'blur(6px)', zIndex: 99999, display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '1rem', boxSizing: 'border-box' }}>
          <div className="pwa-card" style={{ width: '100%', maxWidth: '420px', padding: '1.25rem', display: 'flex', flexDirection: 'column', gap: '1rem', boxShadow: '0 20px 40px rgba(0,0,0,0.3)', boxSizing: 'border-box' }}>
            
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start' }}>
              <div>
                <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)', fontFamily: 'monospace' }}>
                  {selectedProduct.barcode || selectedProduct.sku}
                </div>
                <h3 style={{ margin: '2px 0 0', fontSize: '1.15rem', fontWeight: 800, color: 'var(--text-main)' }}>
                  {selectedProduct.name}
                </h3>
              </div>
              <X size={20} color="var(--text-muted)" style={{ cursor: 'pointer' }} onClick={() => setSelectedProduct(null)} />
            </div>

            {/* Revision Banner if Item already audited */}
            {activeInspection?.items?.find(i => i.product_id === selectedProduct.id) && (
              <div style={{
                background: 'rgba(99, 102, 241, 0.1)',
                border: '1px solid rgba(99, 102, 241, 0.25)',
                borderRadius: '8px',
                padding: '8px 12px',
                fontSize: '0.78rem',
                color: '#6366f1',
                fontWeight: 600
              }}>
                ✏️ <b>Mode Revisi:</b> Produk ini sebelumnya dicatat <b>{activeInspection.items.find(i => i.product_id === selectedProduct.id).physical_quantity} {selectedProduct.unit || 'pcs'}</b>. Ubah angka di bawah untuk merevisi hasil hitung.
              </div>
            )}

            {/* System Info Box */}
            <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '0.5rem', background: 'rgba(128,128,128,0.06)', padding: '12px', borderRadius: '12px', border: '1px solid var(--border-light)' }}>
              <div>
                <div style={{ fontSize: '0.7rem', color: 'var(--text-muted)', fontWeight: 600 }}>STOK SISTEM</div>
                <div style={{ fontSize: '1.15rem', fontWeight: 800, color: '#38bdf8', marginTop: '2px' }}>
                  {selectedProduct.stock} {selectedProduct.unit}
                </div>
              </div>
              <div>
                <div style={{ fontSize: '0.7rem', color: 'var(--text-muted)', fontWeight: 600 }}>HPP SATUAN</div>
                <div style={{ fontSize: '1rem', fontWeight: 700, color: 'var(--text-main)', marginTop: '2px' }}>
                  {formatCurrency(selectedProduct.cost_price)}
                </div>
              </div>
            </div>

            {/* Physical Qty Input Controls */}
            <div>
              <label style={{ fontSize: '0.8rem', fontWeight: 700, color: 'var(--text-muted)' }}>JUMLAH FISIK DI RAK & GUDANG</label>
              
              <div style={{ display: 'flex', alignItems: 'center', gap: '8px', width: '100%', marginTop: '6px', boxSizing: 'border-box' }}>
                <button
                  type="button"
                  onClick={() => setPhysicalQty(prev => Math.max(0, Math.round((prev - 1) * 100) / 100))}
                  style={{ 
                    flex: '0 0 52px',
                    width: '52px', 
                    minWidth: '52px',
                    maxWidth: '52px',
                    height: '48px', 
                    flexShrink: 0,
                    flexGrow: 0,
                    borderRadius: '12px', 
                    border: '1px solid var(--border-light)', 
                    background: 'rgba(128,128,128,0.08)', 
                    color: 'var(--text-main)', 
                    fontSize: '1.2rem', 
                    fontWeight: 800, 
                    cursor: 'pointer',
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    padding: 0,
                    boxSizing: 'border-box'
                  }}
                  title="Kurang 1"
                >
                  -1
                </button>

                <input
                  type="number"
                  step="any"
                  min="0"
                  className="no-spin"
                  value={physicalQty}
                  onChange={(e) => {
                    const v = e.target.value;
                    setPhysicalQty(v === '' ? 0 : (parseFloat(v) || 0));
                  }}
                  onFocus={(e) => e.target.select()}
                  style={{
                    flex: '1 1 0%',
                    minWidth: 0,
                    width: '100%',
                    height: '48px',
                    borderRadius: '12px',
                    border: '2px solid #f59e0b',
                    background: 'rgba(128,128,128,0.06)',
                    color: 'var(--text-main)',
                    fontSize: '1.5rem',
                    fontWeight: 800,
                    textAlign: 'center',
                    outline: 'none',
                    boxSizing: 'border-box'
                  }}
                />

                <button
                  type="button"
                  onClick={() => setPhysicalQty(prev => Math.round((prev + 1) * 100) / 100)}
                  style={{ 
                    flex: '0 0 52px',
                    width: '52px', 
                    minWidth: '52px',
                    maxWidth: '52px',
                    height: '48px', 
                    flexShrink: 0,
                    flexGrow: 0,
                    borderRadius: '12px', 
                    border: '1px solid var(--border-light)', 
                    background: 'rgba(128,128,128,0.08)', 
                    color: 'var(--text-main)', 
                    fontSize: '1.2rem', 
                    fontWeight: 800, 
                    cursor: 'pointer',
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    padding: 0,
                    boxSizing: 'border-box'
                  }}
                  title="Tambah 1"
                >
                  +1
                </button>
              </div>

              {/* Quick Adder Buttons */}
              <div style={{ display: 'flex', gap: '0.5rem', marginTop: '8px' }}>
                {[0, 5, 10, 20].map(add => (
                  <button
                    key={add}
                    type="button"
                    onClick={() => {
                      if (add === 0) setPhysicalQty(0);
                      else setPhysicalQty(prev => prev + add);
                    }}
                    style={{ flex: 1, padding: '7px 4px', borderRadius: '8px', border: '1px solid var(--border-light)', background: 'rgba(128,128,128,0.05)', color: 'var(--text-main)', fontSize: '0.8rem', fontWeight: 700, cursor: 'pointer' }}
                  >
                    {add === 0 ? 'Set 0' : `+${add}`}
                  </button>
                ))}
              </div>
            </div>

            {/* Difference Preview */}
            <div style={{ 
              padding: '12px', 
              borderRadius: '12px', 
              background: (physicalQty - selectedProduct.stock) < 0 ? 'rgba(239, 68, 68, 0.1)' : (physicalQty - selectedProduct.stock) > 0 ? 'rgba(59, 130, 246, 0.1)' : 'rgba(16, 185, 129, 0.1)',
              border: `1px solid ${(physicalQty - selectedProduct.stock) < 0 ? '#ef4444' : (physicalQty - selectedProduct.stock) > 0 ? '#3b82f6' : '#10b981'}`,
              display: 'flex',
              justifyContent: 'space-between',
              alignItems: 'center'
            }}>
              <div>
                <div style={{ fontSize: '0.75rem', fontWeight: 600, color: 'var(--text-muted)' }}>Kalkulasi Selisih:</div>
                <div style={{ 
                  fontSize: '1.05rem', 
                  fontWeight: 800, 
                  color: (physicalQty - selectedProduct.stock) < 0 ? '#ef4444' : (physicalQty - selectedProduct.stock) > 0 ? '#3b82f6' : '#10b981' 
                }}>
                  {(physicalQty - selectedProduct.stock) < 0 ? `${physicalQty - selectedProduct.stock} pcs` : (physicalQty - selectedProduct.stock) > 0 ? `+${physicalQty - selectedProduct.stock} pcs` : 'Sesuai (Cocok)'}
                </div>
              </div>

              <div style={{ textAlign: 'right' }}>
                <div style={{ fontSize: '0.75rem', fontWeight: 600, color: 'var(--text-muted)' }}>Nominal:</div>
                <div style={{ 
                  fontSize: '1rem', 
                  fontWeight: 800, 
                  color: (physicalQty - selectedProduct.stock) < 0 ? '#ef4444' : (physicalQty - selectedProduct.stock) > 0 ? '#3b82f6' : '#10b981' 
                }}>
                  {formatCurrency((physicalQty - selectedProduct.stock) * selectedProduct.cost_price)}
                </div>
              </div>
            </div>

            {/* Notes / Clarification input */}
            <div>
              <label style={{ fontSize: '0.75rem', fontWeight: 700, color: 'var(--text-muted)' }}>Keterangan / Alasan Toko (Opsional)</label>
              <input
                type="text"
                placeholder="Misal: Barang retur belum diinput, rusak di rak"
                value={itemNotes}
                onChange={(e) => setItemNotes(e.target.value)}
                style={{
                  width: '100%',
                  padding: '10px 12px',
                  borderRadius: '10px',
                  border: '1px solid var(--border-light)',
                  background: 'rgba(128,128,128,0.06)',
                  color: 'var(--text-main)',
                  marginTop: '4px',
                  fontSize: '0.85rem',
                  boxSizing: 'border-box'
                }}
              />
            </div>

            {/* Buttons */}
            <div style={{ display: 'flex', gap: '0.5rem', justifyContent: 'flex-end', marginTop: '0.5rem' }}>
              <button
                type="button"
                onClick={() => setSelectedProduct(null)}
                style={{ padding: '10px 16px', borderRadius: '10px', border: '1px solid var(--border-light)', background: 'transparent', color: 'var(--text-muted)', fontWeight: 700, cursor: 'pointer' }}
              >
                Batal
              </button>
              <button
                type="button"
                disabled={savingItem}
                onClick={handleSaveItemCount}
                style={{ padding: '10px 22px', borderRadius: '10px', border: 'none', background: '#f59e0b', color: '#000', fontWeight: 800, cursor: 'pointer' }}
              >
                {savingItem ? 'Menyimpan...' : (activeInspection?.items?.some(i => i.product_id === selectedProduct.id) ? 'Simpan Revisi Qty' : 'Simpan Hitungan')}
              </button>
            </div>
          </div>
        </div>
      )}

      {/* MODAL 3: FINISH INSPECTION */}
      {showFinishModal && activeInspection && (
        <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.65)', backdropFilter: 'blur(6px)', zIndex: 99999, display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '1rem' }}>
          <div className="pwa-card" style={{ width: '100%', maxWidth: '440px', padding: '1.5rem', display: 'flex', flexDirection: 'column', gap: '1.25rem', boxShadow: '0 20px 40px rgba(0,0,0,0.3)' }}>
            
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
              <h3 style={{ margin: 0, fontSize: '1.2rem', fontWeight: 800, color: 'var(--text-main)' }}>
                Selesaikan Sesi Sidak
              </h3>
              <X size={20} color="var(--text-muted)" style={{ cursor: 'pointer' }} onClick={() => setShowFinishModal(false)} />
            </div>

            {/* Summary Highlights */}
            <div style={{ background: 'rgba(128,128,128,0.06)', padding: '14px', borderRadius: '12px', border: '1px solid var(--border-light)', display: 'flex', flexDirection: 'column', gap: '0.5rem' }}>
              <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '0.85rem' }}>
                <span style={{ color: 'var(--text-muted)' }}>Total Item Diperiksa:</span>
                <strong style={{ color: 'var(--text-main)' }}>{activeInspection.total_items_checked} Produk</strong>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '0.85rem' }}>
                <span style={{ color: 'var(--text-muted)' }}>Item Mengalami Selisih:</span>
                <strong style={{ color: activeInspection.total_items_discrepancy > 0 ? '#ef4444' : '#10b981' }}>
                  {activeInspection.total_items_discrepancy} Produk
                </strong>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '0.9rem', borderTop: '1px solid var(--border-light)', paddingTop: '8px' }}>
                <span style={{ color: '#ef4444', fontWeight: 600 }}>Total Kerugian (Minus):</span>
                <strong style={{ color: '#ef4444' }}>-{formatCurrency(activeInspection.total_loss_nominal)}</strong>
              </div>
            </div>

            {/* Witness & Notes inputs */}
            <div>
              <label style={{ fontSize: '0.8rem', fontWeight: 700, color: 'var(--text-muted)' }}>Saksi Pemeriksaan (Kepala Toko / SPV)</label>
              <input
                type="text"
                placeholder="Nama saksi lapangan"
                value={witnessName}
                onChange={(e) => setWitnessName(e.target.value)}
                style={{
                  width: '100%',
                  padding: '10px 12px',
                  borderRadius: '10px',
                  border: '1px solid var(--border-light)',
                  background: 'rgba(128,128,128,0.06)',
                  color: 'var(--text-main)',
                  marginTop: '4px',
                  fontSize: '0.85rem',
                  boxSizing: 'border-box'
                }}
              />
            </div>

            <div>
              <label style={{ fontSize: '0.8rem', fontWeight: 700, color: 'var(--text-muted)' }}>Catatan Temuan Akhir</label>
              <input
                type="text"
                placeholder="Catatan untuk laporan BAP"
                value={finishNotes}
                onChange={(e) => setFinishNotes(e.target.value)}
                style={{
                  width: '100%',
                  padding: '10px 12px',
                  borderRadius: '10px',
                  border: '1px solid var(--border-light)',
                  background: 'rgba(128,128,128,0.06)',
                  color: 'var(--text-main)',
                  marginTop: '4px',
                  fontSize: '0.85rem',
                  boxSizing: 'border-box'
                }}
              />
            </div>

            {/* 2 RETAIL STANDARD DECISION BUTTONS */}
            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem', marginTop: '0.5rem' }}>
              
              {/* Option 1: Save Investigation Pending */}
              <button
                type="button"
                disabled={finishing}
                onClick={() => handleFinishInspection('INVESTIGATION')}
                style={{
                  padding: '14px',
                  borderRadius: '12px',
                  border: '1px solid #38bdf8',
                  background: 'rgba(56, 189, 248, 0.1)',
                  color: '#0284c7',
                  cursor: 'pointer',
                  textAlign: 'left'
                }}
              >
                <div style={{ fontWeight: 800, fontSize: '0.9rem' }}>📋 Simpan Temuan Saja (Investigasi)</div>
                <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)', marginTop: '2px' }}>
                  Stok sistem <b>BELUM diubah</b>. Memberikan waktu klarifikasi dan pencarian fisik di toko.
                </div>
              </button>

              {/* Option 2: Adjust Now */}
              <button
                type="button"
                disabled={finishing}
                onClick={() => handleFinishInspection('ADJUST')}
                style={{
                  padding: '14px',
                  borderRadius: '12px',
                  border: 'none',
                  background: 'linear-gradient(135deg, #10b981, #059669)',
                  color: '#fff',
                  cursor: 'pointer',
                  textAlign: 'left',
                  boxShadow: '0 4px 14px rgba(16, 185, 129, 0.3)'
                }}
              >
                <div style={{ fontWeight: 800, fontSize: '0.9rem' }}>⚡ Simpan & Terapkan Koreksi Stok</div>
                <div style={{ fontSize: '0.75rem', color: 'rgba(255,255,255,0.85)', marginTop: '2px' }}>
                  Stok sistem <b>LANGSUNG disesuaikan</b> detik ini juga dengan membuat dokumen koreksi stok resmi.
                </div>
              </button>
            </div>

            <div style={{ textAlign: 'center' }}>
              <button
                type="button"
                onClick={() => setShowFinishModal(false)}
                style={{ background: 'transparent', border: 'none', color: 'var(--text-muted)', fontSize: '0.8rem', fontWeight: 600, cursor: 'pointer' }}
              >
                Kembali ke Pemeriksaan
              </button>
            </div>
          </div>
        </div>
      )}

      {/* MODAL 4: PRODUK GLOBAL BELUM DITETAPKAN KE CABANG */}
      {unassignedProductPrompt && (
        <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.65)', backdropFilter: 'blur(6px)', zIndex: 99999, display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '1rem' }}>
          <div className="pwa-card" style={{ width: '100%', maxWidth: '400px', padding: '1.5rem', display: 'flex', flexDirection: 'column', gap: '1rem', boxShadow: '0 20px 40px rgba(0,0,0,0.3)', border: '1px solid rgba(245, 158, 11, 0.4)' }}>
            
            <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'center', textAlign: 'center', gap: '0.5rem' }}>
              <div style={{ width: '52px', height: '52px', borderRadius: '50%', background: 'rgba(245, 158, 11, 0.15)', color: '#f59e0b', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
                <AlertTriangle size={28} />
              </div>
              <h3 style={{ margin: 0, fontSize: '1.15rem', fontWeight: 800, color: 'var(--text-main)' }}>
                Belum Ditetapkan ke Cabang
              </h3>
              <p style={{ margin: 0, fontSize: '0.8rem', color: 'var(--text-muted)', lineHeight: 1.4 }}>
                Produk ini terdaftar di <strong>Katalog Global</strong>, namun belum ada di data stok cabang ini.
              </p>
            </div>

            <div style={{ background: 'rgba(128,128,128,0.06)', padding: '12px 14px', borderRadius: '10px', border: '1px solid var(--border-light)' }}>
              <div style={{ fontWeight: 800, fontSize: '0.92rem', color: 'var(--text-main)' }}>
                {unassignedProductPrompt.name}
              </div>
              <div style={{ fontSize: '0.75rem', color: 'var(--text-muted)', fontFamily: 'monospace', marginTop: '3px' }}>
                Barcode: {unassignedProductPrompt.barcode || '-'} &bull; SKU: {unassignedProductPrompt.sku}
              </div>
            </div>

            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.5rem', marginTop: '0.5rem' }}>
              <button
                type="button"
                disabled={isAssigning}
                onClick={() => handleAssignAndCount(unassignedProductPrompt)}
                className="pwa-btn pwa-btn-primary"
                style={{
                  background: 'linear-gradient(135deg, #f59e0b, #d97706)',
                  color: '#fff',
                  padding: '12px',
                  borderRadius: '10px',
                  fontWeight: 700,
                  fontSize: '0.85rem',
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  gap: '6px'
                }}
              >
                {isAssigning ? 'Menetapkan ke Cabang...' : '+ Tetapkan ke Cabang Ini & Hitung'}
              </button>

              <button
                type="button"
                onClick={() => setUnassignedProductPrompt(null)}
                style={{
                  background: 'transparent',
                  border: 'none',
                  color: 'var(--text-muted)',
                  fontSize: '0.8rem',
                  fontWeight: 600,
                  padding: '8px',
                  cursor: 'pointer'
                }}
              >
                Batal
              </button>
            </div>
          </div>
        </div>
      )}

      {/* MODAL 5: DETAIL RIWAYAT SIDAK */}
      {detailInspection && (
        <div
          onClick={(e) => {
            if (e.target === e.currentTarget) setDetailInspection(null);
          }}
          style={{
            position: 'fixed',
            inset: 0,
            background: 'rgba(0,0,0,0.68)',
            backdropFilter: 'blur(6px)',
            zIndex: 99999,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            padding: '0.75rem',
            boxSizing: 'border-box'
          }}
        >
          <div
            className="pwa-card"
            style={{
              width: '100%',
              maxWidth: '540px',
              maxHeight: '90vh',
              padding: 0,
              display: 'flex',
              flexDirection: 'column',
              overflow: 'hidden',
              boxShadow: '0 20px 50px rgba(0,0,0,0.35)'
            }}
          >
            {/* Modal Header */}
            <div style={{
              padding: '1rem 1.15rem',
              borderBottom: '1px solid var(--border-light)',
              display: 'flex',
              justifyContent: 'space-between',
              alignItems: 'flex-start',
              gap: '0.75rem'
            }}>
              <div style={{ minWidth: 0 }}>
                <div style={{ fontSize: '0.7rem', color: 'var(--text-muted)', fontWeight: 700, textTransform: 'uppercase' }}>
                  Detail Hasil Sidak SO
                </div>
                <div style={{ fontSize: '1.1rem', fontWeight: 800, color: '#f59e0b', fontFamily: 'monospace', marginTop: '2px' }}>
                  {detailInspection.audit_number || 'Memuat...'}
                </div>
              </div>
              <button
                type="button"
                onClick={() => setDetailInspection(null)}
                style={{
                  background: 'rgba(128,128,128,0.12)',
                  border: 'none',
                  borderRadius: '8px',
                  width: 32,
                  height: 32,
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  color: 'var(--text-main)',
                  cursor: 'pointer',
                  flexShrink: 0
                }}
                title="Tutup"
              >
                <X size={18} />
              </button>
            </div>

            {/* Modal Body */}
            <div style={{ padding: '1rem 1.15rem', overflowY: 'auto', flex: 1, display: 'flex', flexDirection: 'column', gap: '0.9rem' }}>
              {loadingDetail || detailInspection._loading ? (
                <div style={{ padding: '2.5rem 1rem', textAlign: 'center', color: 'var(--text-muted)', fontSize: '0.88rem' }}>
                  Memuat rincian barang sidak...
                </div>
              ) : (() => {
                const items = detailInspection.items || [];
                const matchCount = items.filter(it => it.status === 'MATCH').length;
                const minusCount = items.filter(it => it.status === 'MINUS').length;
                const plusCount = items.filter(it => it.status === 'PLUS').length;
                const discCount = minusCount + plusCount;

                const q = detailSearch.trim().toLowerCase();
                const filteredItems = items.filter(it => {
                  if (detailFilter === 'discrepancy' && it.status === 'MATCH') return false;
                  if (detailFilter === 'minus' && it.status !== 'MINUS') return false;
                  if (detailFilter === 'plus' && it.status !== 'PLUS') return false;
                  if (detailFilter === 'match' && it.status !== 'MATCH') return false;
                  if (!q) return true;
                  const name = (it.product?.name || '').toLowerCase();
                  const barcode = (it.product?.barcode || '').toLowerCase();
                  const sku = (it.product?.sku || '').toLowerCase();
                  const rack = (it.rack?.rack_name || '').toLowerCase();
                  return name.includes(q) || barcode.includes(q) || sku.includes(q) || rack.includes(q);
                });

                const statusBadge = () => {
                  if (detailInspection.status === 'DRAFT') {
                    return <span style={{ fontSize: '0.72rem', fontWeight: 700, padding: '3px 8px', borderRadius: '6px', background: 'rgba(245, 158, 11, 0.15)', color: '#d97706' }}>Sedang Berjalan</span>;
                  }
                  if (detailInspection.status === 'INVESTIGATION_PENDING') {
                    return <span style={{ fontSize: '0.72rem', fontWeight: 700, padding: '3px 8px', borderRadius: '6px', background: 'rgba(56, 189, 248, 0.15)', color: '#0284c7' }}>Menunggu Investigasi</span>;
                  }
                  if (detailInspection.status === 'ADJUSTED') {
                    return <span style={{ fontSize: '0.72rem', fontWeight: 700, padding: '3px 8px', borderRadius: '6px', background: 'rgba(16, 185, 129, 0.15)', color: '#10b981' }}>Stok Disesuaikan</span>;
                  }
                  return <span style={{ fontSize: '0.72rem', fontWeight: 700, padding: '3px 8px', borderRadius: '6px', background: 'rgba(148, 163, 184, 0.15)', color: '#64748b' }}>Ditutup</span>;
                };

                return (
                  <>
                    {/* Metadata Box */}
                    <div style={{
                      background: 'rgba(128,128,128,0.06)',
                      border: '1px solid var(--border-light)',
                      borderRadius: '12px',
                      padding: '10px 12px',
                      display: 'flex',
                      flexDirection: 'column',
                      gap: '6px',
                      fontSize: '0.78rem'
                    }}>
                      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '0.5rem', flexWrap: 'wrap' }}>
                        <span style={{ color: 'var(--text-muted)' }}>Status</span>
                        {statusBadge()}
                      </div>
                      <div style={{ display: 'flex', justifyContent: 'space-between', gap: '0.5rem' }}>
                        <span style={{ color: 'var(--text-muted)' }}>Cabang</span>
                        <strong style={{ color: 'var(--text-main)', textAlign: 'right' }}>{detailInspection.branch?.name || '-'}</strong>
                      </div>
                      <div style={{ display: 'flex', justifyContent: 'space-between', gap: '0.5rem' }}>
                        <span style={{ color: 'var(--text-muted)' }}>Tanggal</span>
                        <strong style={{ color: 'var(--text-main)' }}>{detailInspection.inspection_date ? String(detailInspection.inspection_date).slice(0, 10) : '-'}</strong>
                      </div>
                      <div style={{ display: 'flex', justifyContent: 'space-between', gap: '0.5rem' }}>
                        <span style={{ color: 'var(--text-muted)' }}>Auditor</span>
                        <strong style={{ color: 'var(--text-main)' }}>{detailInspection.auditor?.name || '-'}</strong>
                      </div>
                      <div style={{ display: 'flex', justifyContent: 'space-between', gap: '0.5rem' }}>
                        <span style={{ color: 'var(--text-muted)' }}>Metode</span>
                        <strong style={{ color: 'var(--text-main)' }}>
                          {detailInspection.inspection_mode === 'FREE_SCAN' ? 'Scan Bebas' : detailInspection.inspection_mode === 'RANDOM_LOTTERY' ? 'Undian Acak' : detailInspection.inspection_mode}
                        </strong>
                      </div>
                      {detailInspection.acknowledged_by && (
                        <div style={{ display: 'flex', justifyContent: 'space-between', gap: '0.5rem' }}>
                          <span style={{ color: 'var(--text-muted)' }}>Saksi Toko</span>
                          <strong style={{ color: 'var(--text-main)' }}>{detailInspection.acknowledged_by}</strong>
                        </div>
                      )}
                      {detailInspection.notes && (
                        <div style={{ borderTop: '1px dashed var(--border-light)', paddingTop: '6px', color: 'var(--text-main)' }}>
                          <span style={{ color: 'var(--text-muted)' }}>Catatan: </span>{detailInspection.notes}
                        </div>
                      )}
                    </div>

                    {/* 4 KPI Mini Cards */}
                    <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '0.5rem' }}>
                      <div style={{ background: 'rgba(128,128,128,0.06)', padding: '9px 11px', borderRadius: '10px', border: '1px solid var(--border-light)' }}>
                        <div style={{ fontSize: '0.68rem', color: 'var(--text-muted)', fontWeight: 700, textTransform: 'uppercase' }}>Item Dicek</div>
                        <div style={{ fontSize: '1.1rem', fontWeight: 800, color: 'var(--text-main)', marginTop: '2px' }}>{items.length}</div>
                      </div>
                      <div style={{ background: 'rgba(128,128,128,0.06)', padding: '9px 11px', borderRadius: '10px', border: '1px solid var(--border-light)' }}>
                        <div style={{ fontSize: '0.68rem', color: 'var(--text-muted)', fontWeight: 700, textTransform: 'uppercase' }}>Item Selisih</div>
                        <div style={{ fontSize: '1.1rem', fontWeight: 800, color: discCount > 0 ? '#ef4444' : '#10b981', marginTop: '2px' }}>{discCount}</div>
                      </div>
                      <div style={{ background: 'rgba(239, 68, 68, 0.08)', padding: '9px 11px', borderRadius: '10px', border: '1px solid rgba(239, 68, 68, 0.2)' }}>
                        <div style={{ fontSize: '0.68rem', color: '#ef4444', fontWeight: 700, textTransform: 'uppercase' }}>Kerugian (Minus)</div>
                        <div style={{ fontSize: '0.95rem', fontWeight: 800, color: '#ef4444', marginTop: '2px' }}>-{formatCurrency(detailInspection.total_loss_nominal || 0)}</div>
                      </div>
                      <div style={{ background: 'rgba(59, 130, 246, 0.08)', padding: '9px 11px', borderRadius: '10px', border: '1px solid rgba(59, 130, 246, 0.2)' }}>
                        <div style={{ fontSize: '0.68rem', color: '#3b82f6', fontWeight: 700, textTransform: 'uppercase' }}>Lebih (Plus)</div>
                        <div style={{ fontSize: '0.95rem', fontWeight: 800, color: '#3b82f6', marginTop: '2px' }}>+{formatCurrency(detailInspection.total_gain_nominal || 0)}</div>
                      </div>
                    </div>

                    {/* Filter Chips & Search */}
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '0.5rem' }}>
                      <div style={{ display: 'flex', gap: '0.35rem', flexWrap: 'wrap' }}>
                        {[
                          { key: 'all', label: `Semua (${items.length})`, activeBg: '#6366f1' },
                          { key: 'discrepancy', label: `Selisih (${discCount})`, activeBg: '#d97706' },
                          { key: 'minus', label: `Minus (${minusCount})`, activeBg: '#ef4444' },
                          { key: 'plus', label: `Plus (${plusCount})`, activeBg: '#3b82f6' },
                          { key: 'match', label: `Cocok (${matchCount})`, activeBg: '#10b981' },
                        ].map(f => (
                          <button
                            key={f.key}
                            type="button"
                            onClick={() => setDetailFilter(f.key)}
                            style={{
                              padding: '5px 10px',
                              borderRadius: '8px',
                              border: `1px solid ${detailFilter === f.key ? f.activeBg : 'var(--border-light)'}`,
                              background: detailFilter === f.key ? f.activeBg : 'rgba(128,128,128,0.06)',
                              color: detailFilter === f.key ? '#fff' : 'var(--text-main)',
                              fontSize: '0.72rem',
                              fontWeight: 700,
                              cursor: 'pointer'
                            }}
                          >
                            {f.label}
                          </button>
                        ))}
                      </div>

                      <div style={{ position: 'relative' }}>
                        <input
                          type="text"
                          placeholder="Cari nama barang / barcode / SKU / rak..."
                          value={detailSearch}
                          onChange={(e) => setDetailSearch(e.target.value)}
                          style={{
                            width: '100%',
                            padding: '9px 32px 9px 34px',
                            borderRadius: '10px',
                            border: '1px solid var(--border-light)',
                            background: 'rgba(128,128,128,0.06)',
                            color: 'var(--text-main)',
                            fontSize: '0.82rem',
                            outline: 'none',
                            boxSizing: 'border-box'
                          }}
                        />
                        <Search size={15} color="var(--text-muted)" style={{ position: 'absolute', left: 10, top: '50%', transform: 'translateY(-50%)' }} />
                        {detailSearch && (
                          <X
                            size={14}
                            color="var(--text-muted)"
                            onClick={() => setDetailSearch('')}
                            style={{ position: 'absolute', right: 10, top: '50%', transform: 'translateY(-50%)', cursor: 'pointer' }}
                          />
                        )}
                      </div>
                    </div>

                    {/* Items List */}
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '0.6rem' }}>
                      {filteredItems.length === 0 ? (
                        <div style={{
                          padding: '1.75rem 1rem',
                          textAlign: 'center',
                          color: 'var(--text-muted)',
                          fontSize: '0.82rem',
                          border: '1px dashed var(--border-light)',
                          borderRadius: '10px'
                        }}>
                          {items.length === 0
                            ? 'Belum ada barang yang dihitung pada sesi sidak ini.'
                            : 'Tidak ada barang yang cocok dengan filter / pencarian.'}
                        </div>
                      ) : (
                        filteredItems.map((it, idx) => {
                          const discQty = parseFloat(it.discrepancy_quantity) || 0;
                          const isMinus = discQty < 0;
                          const isPlus = discQty > 0;
                          const unit = it.product?.unit_of_measure || it.product?.unit || 'pcs';

                          return (
                            <div
                              key={it.id}
                              style={{
                                background: 'rgba(128,128,128,0.04)',
                                border: '1px solid var(--border-light)',
                                borderLeft: `4px solid ${isMinus ? '#ef4444' : isPlus ? '#3b82f6' : '#10b981'}`,
                                borderRadius: '10px',
                                padding: '10px 12px',
                                display: 'flex',
                                flexDirection: 'column',
                                gap: '6px'
                              }}
                            >
                              <div>
                                <div style={{ fontWeight: 800, fontSize: '0.86rem', color: 'var(--text-main)' }}>
                                  {idx + 1}. {it.product?.name || 'Produk'}
                                </div>
                                <div style={{ fontSize: '0.72rem', color: 'var(--text-muted)', fontFamily: 'monospace', marginTop: '2px' }}>
                                  {it.product?.barcode || it.product?.sku || '-'} {it.rack ? `• Rak: ${it.rack.rack_name}` : ''}
                                </div>
                              </div>

                              <div style={{
                                display: 'flex',
                                justifyContent: 'space-between',
                                alignItems: 'center',
                                background: 'rgba(128,128,128,0.06)',
                                padding: '7px 10px',
                                borderRadius: '8px',
                                fontSize: '0.8rem'
                              }}>
                                <div>
                                  <span style={{ fontSize: '0.7rem', color: 'var(--text-muted)' }}>Sistem: </span>
                                  <strong style={{ color: 'var(--text-main)' }}>{it.system_quantity}</strong>
                                </div>
                                <div>
                                  <span style={{ fontSize: '0.7rem', color: 'var(--text-muted)' }}>Fisik: </span>
                                  <strong style={{ color: '#f59e0b' }}>{it.physical_quantity}</strong>
                                </div>
                                <div>
                                  <span style={{
                                    fontSize: '0.75rem',
                                    fontWeight: 800,
                                    padding: '2px 7px',
                                    borderRadius: '6px',
                                    background: isMinus ? 'rgba(239, 68, 68, 0.15)' : isPlus ? 'rgba(59, 130, 246, 0.15)' : 'rgba(16, 185, 129, 0.15)',
                                    color: isMinus ? '#ef4444' : isPlus ? '#3b82f6' : '#10b981'
                                  }}>
                                    {isMinus ? `${it.discrepancy_quantity} ${unit}` : isPlus ? `+${it.discrepancy_quantity} ${unit}` : 'Cocok'}
                                  </span>
                                </div>
                              </div>

                              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', fontSize: '0.73rem' }}>
                                <span style={{ color: 'var(--text-muted)' }}>HPP: {formatCurrency(it.unit_cost)}</span>
                                <span style={{ fontWeight: 800, color: isMinus ? '#ef4444' : isPlus ? '#3b82f6' : '#10b981' }}>
                                  Selisih: {isMinus ? `-${formatCurrency(Math.abs(it.discrepancy_cost))}` : isPlus ? `+${formatCurrency(it.discrepancy_cost)}` : 'Rp 0'}
                                </span>
                              </div>

                              {it.clarification_notes && (
                                <div style={{ fontSize: '0.73rem', color: 'var(--text-main)', background: 'rgba(128,128,128,0.08)', padding: '5px 8px', borderRadius: '6px' }}>
                                  💬 {it.clarification_notes}
                                </div>
                              )}
                            </div>
                          );
                        })
                      )}
                    </div>
                  </>
                );
              })()}
            </div>

            {/* Modal Footer */}
            {!loadingDetail && !detailInspection._loading && (
              <div style={{
                padding: '0.85rem 1.15rem',
                borderTop: '1px solid var(--border-light)',
                display: 'flex',
                gap: '0.5rem',
                justifyContent: 'flex-end',
                flexWrap: 'wrap'
              }}>
                <a
                  href={`/stock-audits/${detailInspection.id}/print-bap`}
                  target="_blank"
                  rel="noreferrer"
                  style={{
                    background: 'rgba(128,128,128,0.12)',
                    color: 'var(--text-main)',
                    padding: '9px 14px',
                    borderRadius: '8px',
                    fontSize: '0.78rem',
                    fontWeight: 700,
                    textDecoration: 'none',
                    display: 'flex',
                    alignItems: 'center',
                    gap: '4px'
                  }}
                >
                  <Printer size={14} /> Cetak BAP
                </a>

                {detailInspection.status === 'INVESTIGATION_PENDING' && detailInspection.total_items_discrepancy > 0 && (
                  <button
                    type="button"
                    onClick={() => handleApplyAdjustmentFromHistory(detailInspection.id)}
                    style={{
                      background: '#10b981',
                      color: '#fff',
                      border: 'none',
                      padding: '9px 14px',
                      borderRadius: '8px',
                      fontSize: '0.78rem',
                      fontWeight: 700,
                      cursor: 'pointer',
                      display: 'flex',
                      alignItems: 'center',
                      gap: '4px'
                    }}
                  >
                    <Check size={14} /> Terapkan Koreksi
                  </button>
                )}

                <button
                  type="button"
                  onClick={() => setDetailInspection(null)}
                  style={{
                    background: 'transparent',
                    border: '1px solid var(--border-light)',
                    color: 'var(--text-muted)',
                    padding: '9px 14px',
                    borderRadius: '8px',
                    fontSize: '0.78rem',
                    fontWeight: 700,
                    cursor: 'pointer'
                  }}
                >
                  Tutup
                </button>
              </div>
            )}
          </div>
        </div>
      )}

    </div>
  );
}
