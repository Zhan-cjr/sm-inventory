import React, { useState, useEffect } from 'react';
import { 
  ShieldCheck, 
  FileText, 
  Check, 
  X, 
  Eye, 
  Clock, 
  User, 
  Store, 
  Building,
  CheckCircle2
} from 'lucide-react';
import { MobileDocReviewModal } from './MobileDocReviewModal';
import { MobileRejectReasonModal } from './MobileRejectReasonModal';

export function MobileAuthQueue({ authToken, user }) {
  const [activeTab, setActiveTab] = useState('pos'); // 'pos' or 'docs'
  const [requests, setRequests] = useState([]);
  const [loading, setLoading] = useState(true);
  const [branches, setBranches] = useState([]);
  const [selectedBranchId, setSelectedBranchId] = useState(user?.branch_id || '');

  const isAdmin = ['ADMIN', 'SUPER_ADMIN'].includes(user?.role?.toUpperCase());
  const showBranchSelector = !user?.branch_id || isAdmin;

  const hasPosAuth = user?.pos_authorizations && user.pos_authorizations.length > 0;
  const hasDocAuth = user?.custom_authorizations?.includes('APPROVE_PO') || user?.custom_authorizations?.includes('APPROVE_STOCK_ADJUSTMENT') || user?.custom_authorizations?.includes('APPROVE_GR_OVERQUANTITY');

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

  const [docRequests, setDocRequests] = useState([]);
  const [loadingDocs, setLoadingDocs] = useState(true);
  const [showModal, setShowModal] = useState(false);
  const [modalData, setModalData] = useState(null);
  const [modalLoading, setModalLoading] = useState(false);
  const [showRejectModal, setShowRejectModal] = useState(false);
  const [rejectId, setRejectId] = useState(null);
  const [rejectFlaggedItemIds, setRejectFlaggedItemIds] = useState([]);
  const [rejectReason, setRejectReason] = useState('');

  const fetchRequests = () => {
    if (showBranchSelector && !selectedBranchId) return;

    // Fetch POS Authorizations
    fetch(`/api/v1/authorizations/pending?branch_id=${selectedBranchId}`, {
      headers: { 'Authorization': `Bearer ${authToken}` }
    })
      .then(res => res.json())
      .then(data => {
        setRequests(data.data || []);
        setLoading(false);
      })
      .catch(err => {
        console.error(err);
        setLoading(false);
      });

    // Fetch Document Approvals
    fetch(`/api/v1/document-approvals/pending?branch_id=${selectedBranchId}`, {
      headers: { 'Authorization': `Bearer ${authToken}` }
    })
      .then(res => res.json())
      .then(data => {
        setDocRequests(data.data || []);
        setLoadingDocs(false);
      })
      .catch(err => {
        console.error(err);
        setLoadingDocs(false);
      });
  };

  useEffect(() => {
    if (showBranchSelector && !selectedBranchId) return;
    
    fetchRequests();
    const interval = setInterval(fetchRequests, 3000);
    return () => clearInterval(interval);
  }, [authToken, selectedBranchId, showBranchSelector]);

  const handleAction = (id, type) => {
    fetch(`/api/v1/authorizations/${id}/${type}`, {
      method: 'POST',
      headers: { 'Authorization': `Bearer ${authToken}` }
    })
      .then(res => res.json())
      .then(() => fetchRequests())
      .catch(err => console.error(err));
  };

  const handleRejectClick = (id, flaggedIds = []) => {
    setRejectId(id);
    setRejectFlaggedItemIds(Array.isArray(flaggedIds) ? flaggedIds : []);
    setRejectReason('');
    setShowRejectModal(true);
  };

  const handleDocAction = (id, action, reason = '', flaggedIds = []) => {
    let payload = {};
    if (action === 'reject') {
      if (reason.trim() === '') {
        alert("Alasan penolakan wajib diisi.");
        return;
      }
      payload = { notes: reason, flagged_item_ids: flaggedIds };
    }

    fetch(`/api/v1/document-approvals/${id}/${action}`, {
      method: 'POST',
      headers: { 
        'Authorization': `Bearer ${authToken}`,
        'Content-Type': 'application/json'
      },
      body: JSON.stringify(payload)
    })
      .then(res => res.json())
      .then(() => {
        setShowModal(false);
        fetchRequests();
      })
      .catch(err => console.error(err));
  };

  const handleReview = (id) => {
    setModalLoading(true);
    setShowModal(true);
    setModalData(null);
    fetch(`/api/v1/document-approvals/${id}/details`, {
      headers: { 'Authorization': `Bearer ${authToken}` }
    })
      .then(res => res.json())
      .then(data => {
        setModalData({ ...data, id });
        setModalLoading(false);
      })
      .catch(err => {
        console.error(err);
        setModalLoading(false);
      });
  };

  const canApprovePO = user?.custom_authorizations?.includes('APPROVE_PO');
  const canApproveStock = user?.custom_authorizations?.includes('APPROVE_STOCK_ADJUSTMENT');
  const canApproveGR = user?.custom_authorizations?.includes('APPROVE_GR_OVERQUANTITY');

  const poRequests = docRequests.filter(req => req.type === 'Otorisasi PO');
  const stockRequests = docRequests.filter(req => req.type === 'Otorisasi Koreksi Stok');
  const grRequests = docRequests.filter(req => req.type === 'Otorisasi Penerimaan Qty Gudang');

  const totalPendingPos = requests.length;
  const totalPendingDocs = docRequests.length;

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '1.25rem', animation: 'fadeIn 0.3s ease-out' }}>
      
      {/* Title Header */}
      <div>
        <div style={{ fontSize: '0.8rem', color: 'var(--text-muted)', textTransform: 'uppercase', letterSpacing: '0.5px', fontWeight: 600 }}>
          Persetujuan Supervisor
        </div>
        <h2 style={{ fontSize: '1.4rem', fontWeight: 800, margin: 0, color: 'var(--text-main)' }}>
          Antrean Otorisasi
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

      {/* Segmented Control Tab Switcher */}
      <div className="segmented-control">
        <button 
          className={activeTab === 'pos' ? 'active' : ''} 
          onClick={() => setActiveTab('pos')}
          style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '6px' }}
        >
          <ShieldCheck size={16} /> Supervisi POS
          {totalPendingPos > 0 && (
            <span style={{ background: '#ef4444', color: 'white', fontSize: '0.65rem', fontWeight: 800, padding: '1px 6px', borderRadius: '99px' }}>
              {totalPendingPos}
            </span>
          )}
        </button>
        <button 
          className={activeTab === 'docs' ? 'active' : ''} 
          onClick={() => setActiveTab('docs')}
          style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '6px' }}
        >
          <FileText size={16} /> Dokumen & PO
          {totalPendingDocs > 0 && (
            <span style={{ background: '#3b82f6', color: 'white', fontSize: '0.65rem', fontWeight: 800, padding: '1px 6px', borderRadius: '99px' }}>
              {totalPendingDocs}
            </span>
          )}
        </button>
      </div>

      {/* TAB 1: POS Supervisor Requests */}
      {activeTab === 'pos' && (
        <div>
          {loading && requests.length === 0 ? (
            <div style={{ textAlign: 'center', padding: '2rem' }}>
              <div className="spin" style={{ width: '32px', height: '32px', border: '3px solid #10b981', borderTopColor: 'transparent', borderRadius: '50%', margin: '0 auto' }}></div>
              <div style={{ fontSize: '0.85rem', color: 'var(--text-muted)', marginTop: '0.75rem' }}>Memeriksa permintaan otorisasi POS...</div>
            </div>
          ) : requests.length === 0 ? (
            <div className="pwa-card" style={{ textAlign: 'center', padding: '2rem' }}>
              <CheckCircle2 size={40} color="#10b981" style={{ margin: '0 auto 0.75rem' }} />
              <h3 style={{ fontSize: '1.1rem', fontWeight: 700, margin: '0 0 4px', color: 'var(--text-main)' }}>Tidak Ada Antrean POS</h3>
              <p style={{ fontSize: '0.85rem', color: 'var(--text-muted)' }}>Semua transaksi POS kasir berjalan normal tanpa pending otorisasi.</p>
            </div>
          ) : (
            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.85rem' }}>
              {requests.map(req => (
                <div key={req.id} className="pwa-card" style={{ borderLeft: '4px solid #f59e0b' }}>
                  <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.65rem' }}>
                    <span style={{ fontWeight: 800, color: '#f59e0b', fontSize: '0.95rem', background: 'rgba(245, 158, 11, 0.12)', padding: '4px 10px', borderRadius: '8px' }}>
                      {req.action}
                    </span>
                    <span style={{ fontSize: '0.75rem', color: 'var(--text-muted)', display: 'flex', alignItems: 'center', gap: '4px' }}>
                      <Clock size={14} /> {new Date(req.created_at).toLocaleTimeString('id-ID')}
                    </span>
                  </div>

                  <div style={{ display: 'flex', flexDirection: 'column', gap: '4px', marginBottom: '1rem', fontSize: '0.85rem', color: 'var(--text-muted)' }}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: '6px' }}>
                      <User size={15} /> Diminta oleh: <strong style={{ color: 'var(--text-main)' }}>{req.cashier?.name || 'Kasir'}</strong>
                    </div>
                    <div style={{ display: 'flex', alignItems: 'center', gap: '6px' }}>
                      <Building size={15} /> Cabang: <strong style={{ color: 'var(--text-main)' }}>{req.branch?.name || 'Cabang POS'}</strong>
                    </div>
                  </div>

                  <div style={{ display: 'flex', gap: '0.75rem' }}>
                    <button 
                      onClick={() => handleAction(req.id, 'reject')}
                      style={{ flex: 1, padding: '0.75rem', borderRadius: '14px', border: '1px solid rgba(239, 68, 68, 0.3)', background: 'rgba(239, 68, 68, 0.1)', color: '#ef4444', fontWeight: 800, fontSize: '0.88rem', cursor: 'pointer', display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '6px' }}
                    >
                      <X size={16} /> TOLAK
                    </button>
                    <button 
                      onClick={() => handleAction(req.id, 'approve')}
                      style={{ flex: 1, padding: '0.75rem', borderRadius: '14px', border: 'none', background: 'linear-gradient(135deg, #10b981 0%, #059669 100%)', color: 'white', fontWeight: 800, fontSize: '0.88rem', cursor: 'pointer', display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '6px', boxShadow: '0 4px 14px rgba(16, 185, 129, 0.3)' }}
                    >
                      <Check size={16} /> SETUJUI
                    </button>
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>
      )}

      {/* TAB 2: Document Approvals (PO, Stock, GR) */}
      {activeTab === 'docs' && (
        <div>
          {loadingDocs && docRequests.length === 0 ? (
            <div style={{ textAlign: 'center', padding: '2rem' }}>
              <div className="spin" style={{ width: '32px', height: '32px', border: '3px solid #3b82f6', borderTopColor: 'transparent', borderRadius: '50%', margin: '0 auto' }}></div>
              <div style={{ fontSize: '0.85rem', color: 'var(--text-muted)', marginTop: '0.75rem' }}>Memuat persetujuan dokumen...</div>
            </div>
          ) : docRequests.length === 0 ? (
            <div className="pwa-card" style={{ textAlign: 'center', padding: '2rem' }}>
              <CheckCircle2 size={40} color="#3b82f6" style={{ margin: '0 auto 0.75rem' }} />
              <h3 style={{ fontSize: '1.1rem', fontWeight: 700, margin: '0 0 4px', color: 'var(--text-main)' }}>Tidak Ada Dokumen Pending</h3>
              <p style={{ fontSize: '0.85rem', color: 'var(--text-muted)' }}>Semua dokumen Purchase Order & Koreksi Stok telah diproses.</p>
            </div>
          ) : (
            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.85rem' }}>
              {docRequests.map(req => (
                <div key={req.id} className="pwa-card" style={{ borderLeft: '4px solid #3b82f6' }}>
                  <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.65rem' }}>
                    <span style={{ fontWeight: 800, color: '#3b82f6', fontSize: '0.9rem', background: 'rgba(59, 130, 246, 0.12)', padding: '4px 10px', borderRadius: '8px' }}>
                      {req.type} ({req.number})
                    </span>
                    <span style={{ fontSize: '0.75rem', color: 'var(--text-muted)', display: 'flex', alignItems: 'center', gap: '4px' }}>
                      <Clock size={14} /> {new Date(req.created_at).toLocaleTimeString('id-ID')}
                    </span>
                  </div>

                  <div style={{ display: 'flex', flexDirection: 'column', gap: '4px', marginBottom: '0.85rem', fontSize: '0.85rem', color: 'var(--text-muted)' }}>
                    <div>Total Nominal / Qty: <strong style={{ color: 'var(--text-main)', fontSize: '0.95rem' }}>{req.type === 'Otorisasi Penerimaan Qty Gudang' ? req.total + ' item' : 'Rp ' + parseFloat(req.total).toLocaleString('id-ID')}</strong></div>
                    <div>Dibuat oleh: <strong style={{ color: 'var(--text-main)' }}>{req.created_by}</strong></div>
                    {req.supplier_name && <div>Supplier: <strong style={{ color: 'var(--text-main)' }}>{req.supplier_name}</strong></div>}
                    {req.over_order_reason ? (
                      <div style={{ color: '#d97706', background: 'rgba(245, 158, 11, 0.1)', border: '1px solid rgba(245, 158, 11, 0.25)', padding: '4px 8px', borderRadius: '6px', fontSize: '0.8rem', marginTop: '4px', fontWeight: 600 }}>
                        📝 Alasan Over-Order: &ldquo;{req.over_order_reason}&rdquo;
                      </div>
                    ) : req.notes ? (
                      <div style={{ color: '#f59e0b', fontStyle: 'italic', marginTop: '2px' }}>Catatan: &ldquo;{req.notes}&rdquo;</div>
                    ) : null}
                  </div>

                  <div style={{ display: 'flex', gap: '0.5rem' }}>
                    <button 
                      onClick={() => handleRejectClick(req.id)}
                      style={{ flex: 1, padding: '0.65rem', borderRadius: '12px', border: '1px solid rgba(239, 68, 68, 0.3)', background: 'transparent', color: '#ef4444', fontWeight: 700, fontSize: '0.8rem', cursor: 'pointer' }}
                    >
                      Tolak
                    </button>
                    <button 
                      onClick={() => handleReview(req.id)}
                      style={{ flex: 1, padding: '0.65rem', borderRadius: '12px', border: '1px solid #3b82f6', background: 'rgba(59, 130, 246, 0.1)', color: '#3b82f6', fontWeight: 700, fontSize: '0.8rem', cursor: 'pointer', display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '4px' }}
                    >
                      <Eye size={15} /> Rincian
                    </button>
                    <button 
                      onClick={() => handleDocAction(req.id, 'approve')}
                      style={{ flex: 1, padding: '0.65rem', borderRadius: '12px', border: 'none', background: '#10b981', color: 'white', fontWeight: 800, fontSize: '0.8rem', cursor: 'pointer' }}
                    >
                      Setujui
                    </button>
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>
      )}

      {/* Review Details Sheet Modal */}
      <MobileDocReviewModal
        isOpen={showModal}
        onClose={() => setShowModal(false)}
        loading={modalLoading}
        data={modalData}
        authToken={authToken}
        onReject={(id, flaggedIds) => {
          setShowModal(false);
          handleRejectClick(id, flaggedIds);
        }}
        onApprove={(id) => handleDocAction(id, 'approve')}
      />

      {/* Reject Reason Modal */}
      <MobileRejectReasonModal
        isOpen={showRejectModal}
        onClose={() => setShowRejectModal(false)}
        rejectReason={rejectReason}
        setRejectReason={setRejectReason}
        flaggedCount={rejectFlaggedItemIds.length}
        onConfirm={() => {
          handleDocAction(rejectId, 'reject', rejectReason, rejectFlaggedItemIds);
          setShowRejectModal(false);
        }}
      />

    </div>
  );
}
