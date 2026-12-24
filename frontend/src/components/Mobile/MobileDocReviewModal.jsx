import React, { useState, useEffect } from 'react';
import { createPortal } from 'react-dom';
import { X, History, ChevronLeft, ChevronRight, Flag } from 'lucide-react';

export function MobileDocReviewModal({
  isOpen,
  onClose,
  loading,
  data,
  authToken,
  onReject,
  onApprove
}) {
  const [stockCardOpen, setStockCardOpen] = useState(false);
  const [stockCardLoading, setStockCardLoading] = useState(false);
  const [stockCardError, setStockCardError] = useState(null);
  const [stockCardData, setStockCardData] = useState(null);
  const [stockCardParams, setStockCardParams] = useState({ productId: null, branchId: null, page: 1 });
  const [flaggedItemIds, setFlaggedItemIds] = useState([]);
  const [showAllRevisionItems, setShowAllRevisionItems] = useState(false);

  useEffect(() => {
    if (!isOpen) {
      setStockCardOpen(false);
      setStockCardData(null);
      setStockCardError(null);
      setStockCardParams({ productId: null, branchId: null, page: 1 });
      setFlaggedItemIds([]);
      setShowAllRevisionItems(false);
    }
  }, [isOpen]);

  const toggleFlagItem = (itemId) => {
    if (!itemId) return;
    setFlaggedItemIds((prev) =>
      prev.includes(itemId) ? prev.filter((id) => id !== itemId) : [...prev, itemId]
    );
  };

  const fetchStockCardPage = async (productId, branchId, page = 1) => {
    if (!productId || !branchId) return;
    setStockCardOpen(true);
    setStockCardLoading(true);
    setStockCardError(null);
    setStockCardParams({ productId, branchId, page });

    try {
      const token = authToken || localStorage.getItem('pos_token');
      const res = await fetch(
        `/api/v1/document-approvals/stock-card/${encodeURIComponent(productId)}?branch_id=${encodeURIComponent(branchId)}&page=${page}&per_page=15`,
        {
          headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
          },
        }
      );
      const json = await res.json();
      if (!res.ok) {
        throw new Error(json.message || 'Gagal memuat kartu stok.');
      }
      setStockCardData(json);
    } catch (err) {
      setStockCardError(err.message || 'Gagal memuat kartu stok.');
    } finally {
      setStockCardLoading(false);
    }
  };

  const handleOpenStockCard = (productId, branchId) => {
    setStockCardData(null);
    fetchStockCardPage(productId, branchId, 1);
  };

  if (!isOpen) return null;

  return createPortal(
    <>
      <div
        style={{
          position: 'fixed',
          top: 0,
          left: 0,
          right: 0,
          bottom: 0,
          background: 'rgba(0,0,0,0.72)',
          zIndex: 99999,
          display: 'flex',
          justifyContent: 'center',
          alignItems: 'flex-end',
          animation: 'fadeIn 0.2s ease-out'
        }}
        onClick={onClose}
      >
        <div
          className="pwa-card"
          style={{
            width: '100%',
            maxWidth: '500px',
            maxHeight: '85vh',
            overflowY: 'auto',
            borderBottomLeftRadius: 0,
            borderBottomRightRadius: 0,
            padding: '1.5rem',
            animation: 'slideUp 0.3s ease-out'
          }}
          onClick={(e) => e.stopPropagation()}
        >
          <div
            style={{
              display: 'flex',
              justifyContent: 'space-between',
              alignItems: 'center',
              marginBottom: '1rem',
              borderBottom: '1px solid var(--border-light)',
              paddingBottom: '0.75rem'
            }}
          >
            <h3 style={{ margin: 0, fontSize: '1.1rem', fontWeight: 800, color: 'var(--text-main)' }}>
              Rincian Items Dokumen
            </h3>
            <button
              onClick={onClose}
              style={{ background: 'none', border: 'none', color: 'var(--text-muted)', cursor: 'pointer' }}
            >
              <X size={20} />
            </button>
          </div>

          {loading ? (
            <div style={{ textAlign: 'center', padding: '2rem' }}>
              <div
                className="spin"
                style={{
                  width: '30px',
                  height: '30px',
                  border: '3px solid #3b82f6',
                  borderTopColor: 'transparent',
                  borderRadius: '50%',
                  margin: '0 auto'
                }}
              />
            </div>
          ) : data ? (
            <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
              <div style={{ fontSize: '0.85rem', color: 'var(--text-muted)' }}>
                <div>No: <strong style={{ color: 'var(--text-main)' }}>{data.number}</strong></div>
                <div>Tipe: <strong style={{ color: '#3b82f6' }}>{data.type}</strong></div>
                {data.branch_name && <div>Cabang: <strong style={{ color: 'var(--text-main)' }}>{data.branch_name}</strong></div>}
                {data.supplier && <div>Supplier: <strong style={{ color: 'var(--text-main)' }}>{data.supplier}</strong></div>}
                {data.type === 'Otorisasi PO' && data.visit_cycle_days > 0 && (
                  <div>
                    Siklus Kunjungan:{' '}
                    <strong style={{ color: 'var(--text-main)' }}>
                      {data.visit_cycle_days} Hari{data.lead_time_days > 0 ? ` (Lead Time: ${data.lead_time_days} Hari)` : ''}
                    </strong>
                  </div>
                )}
                {data.over_order_reason && (
                  <div style={{ marginTop: '6px', padding: '6px 10px', background: '#fffbeb', border: '1px solid #f59e0b', borderRadius: '8px', color: '#92400e', fontWeight: 600, maxHeight: '110px', overflowY: 'auto', fontSize: '0.78rem', lineHeight: 1.4 }}>
                    📝 Alasan Over-Order: &ldquo;{data.over_order_reason}&rdquo;
                  </div>
                )}
                {data.notes && !data.over_order_reason && (
                  <div style={{ marginTop: '4px', fontStyle: 'italic' }}>
                    Catatan: &ldquo;{data.notes}&rdquo;
                  </div>
                )}
              </div>

              {data.type === 'Otorisasi PO' && data.risk_summary && (data.risk_summary.slow_count > 0 || data.risk_summary.over_count > 0) && (() => {
                const rs = data.risk_summary;
                const isHighRisk = (rs.slow_percent ?? 0) >= 50;
                return (
                  <div
                    style={{
                      padding: '0.75rem 0.85rem',
                      borderRadius: '12px',
                      background: isHighRisk ? '#fef2f2' : '#fffbeb',
                      border: isHighRisk ? '1.5px solid #ef4444' : '1.5px solid #f59e0b',
                      fontSize: '0.78rem',
                      lineHeight: 1.5,
                      color: isHighRisk ? '#7f1d1d' : '#78350f',
                    }}
                  >
                    <div style={{ fontWeight: 800, fontSize: '0.82rem', marginBottom: '4px', color: isHighRisk ? '#b91c1c' : '#b45309' }}>
                      {isHighRisk ? '🚨 Peringatan Cash Flow PO' : '⚠️ Analisa Dampak PO'}
                    </div>
                    {data.visit_cycle_days > 0 && (
                      <div>
                        • Siklus Kunjungan Supplier: <strong>{data.visit_cycle_days} hari</strong>
                        {data.lead_time_days > 0 ? ` (Lead Time: ${data.lead_time_days} hari)` : ''}
                      </div>
                    )}
                    {rs.slow_count > 0 && (
                      <div>
                        • Lambat / Belum Laku: <strong>{rs.slow_count}/{rs.total_count} item</strong> ({rs.slow_percent}% — Rp {parseFloat(rs.slow_amount).toLocaleString('id-ID')})
                      </div>
                    )}
                    {rs.over_count > 0 && (
                      <div>
                        • Melebihi Saran: <strong>{rs.over_count} item</strong> (+{parseFloat(rs.over_excess_qty || 0).toLocaleString('id-ID')} qty — selisih Rp {parseFloat(rs.over_excess_amount || 0).toLocaleString('id-ID')})
                      </div>
                    )}
                    <div>
                      • Fast Moving: <strong style={{ color: '#047857' }}>{rs.healthy_count} item ({rs.healthy_percent}% — Rp {parseFloat(rs.healthy_amount).toLocaleString('id-ID')})</strong>
                    </div>
                    <div style={{ marginTop: '5px', fontSize: '0.74rem', color: isHighRisk ? '#991b1b' : '#92400e', fontWeight: 500 }}>
                      {isHighRisk
                        ? `💡 ${rs.slow_percent}% nilai PO ini masuk ke barang lambat/belum laku. Dana Rp ${parseFloat(rs.slow_amount).toLocaleString('id-ID')} berisiko tertahan lebih lama di rak.`
                        : rs.slow_count > 0
                          ? `💡 Pertimbangkan menunda/mengecilkan item lambat laku agar modal fokus di Fast Moving.`
                          : `💡 Pastikan kelebihan order (+${parseFloat(rs.over_excess_qty || 0).toLocaleString('id-ID')} qty) sesuai kebutuhan atau minimal kemasan dus.`}
                    </div>
                  </div>
                );
              })()}

              {data.type === 'Otorisasi PO' && (data.revision_summary?.is_revision || data.items?.some(i => i.revision_status)) && (() => {
                const deletedItems = data.revision_summary?.deleted_items || [];
                const revisedCount = (data.items || []).filter(i => i.revision_status).length;
                return (
                  <div
                    style={{
                      padding: '0.75rem 0.85rem',
                      borderRadius: '12px',
                      background: '#eff6ff',
                      border: '1.5px solid #3b82f6',
                      fontSize: '0.78rem',
                      lineHeight: 1.45,
                      color: '#1e3a8a',
                    }}
                  >
                    <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px', flexWrap: 'wrap' }}>
                      <div style={{ fontWeight: 800, fontSize: '0.82rem', color: '#1d4ed8' }}>
                        🔄 PO Hasil Revisi ({revisedCount} item diubah{deletedItems.length > 0 ? `, ${deletedItems.length} dihapus` : ''})
                      </div>
                      {revisedCount > 0 && (data.items?.length || 0) > revisedCount && (
                        <button
                          type="button"
                          onClick={() => setShowAllRevisionItems(prev => !prev)}
                          style={{
                            padding: '3px 9px',
                            borderRadius: '8px',
                            border: '1px solid #2563eb',
                            background: showAllRevisionItems ? '#ffffff' : '#2563eb',
                            color: showAllRevisionItems ? '#1d4ed8' : '#ffffff',
                            fontSize: '0.72rem',
                            fontWeight: 700,
                            cursor: 'pointer',
                          }}
                        >
                          {showAllRevisionItems ? `Fokus Item Revisi (${revisedCount})` : `Lihat Semua Item (${data.items.length})`}
                        </button>
                      )}
                    </div>
                    {deletedItems.length > 0 && (
                      <div style={{ marginTop: '6px', paddingTop: '5px', borderTop: '1px dashed #93c5fd', fontSize: '0.74rem' }}>
                        <strong>🗑️ Item yang dihapus saat revisi:</strong>
                        {deletedItems.map((di, i) => (
                          <div key={i}>
                            • {di.product_name} (Qty sebelumnya: {parseFloat(di.qty || 0).toLocaleString('id-ID')}){di.was_flagged ? ' — [Ex-Ditolak]' : ''}
                          </div>
                        ))}
                      </div>
                    )}
                  </div>
                );
              })()}

              <div style={{ display: 'flex', flexDirection: 'column', gap: '0.65rem' }}>
                {(() => {
                  if (data.type === 'Otorisasi Penerimaan Qty Gudang') {
                    return data.items?.filter(item => item.diff > 0);
                  }
                  const hasRevisions = data.type === 'Otorisasi PO' && (data.items || []).some(i => i.revision_status);
                  if (hasRevisions && !showAllRevisionItems) {
                    return (data.items || []).filter(i => i.revision_status);
                  }
                  return data.items;
                })()?.map((item, idx) => {
                  const isFlagged = data.type === 'Otorisasi PO' && item.id && flaggedItemIds.includes(item.id);
                  const revStatus = item.revision_status;
                  return (
                  <div
                    key={item.id || idx}
                    style={{
                      background: isFlagged ? 'rgba(239, 68, 68, 0.12)' : revStatus ? 'rgba(59, 130, 246, 0.06)' : 'rgba(255,255,255,0.04)',
                      border: isFlagged ? '1px solid rgba(239, 68, 68, 0.55)' : revStatus ? '1.5px solid #3b82f6' : '1px solid var(--border-light)',
                      padding: '0.85rem',
                      borderRadius: '14px'
                    }}
                  >
                    {revStatus && (
                      <div style={{ marginBottom: '6px', display: 'flex', flexWrap: 'wrap', gap: '4px', alignItems: 'center' }}>
                        <span
                          style={{
                            display: 'inline-block',
                            padding: '2px 8px',
                            borderRadius: '6px',
                            fontSize: '0.72rem',
                            fontWeight: 800,
                            background: revStatus === 'revised_rejected' ? '#dbeafe' : revStatus === 'added' ? '#dcfce7' : '#fef3c7',
                            color: revStatus === 'revised_rejected' ? '#1e40af' : revStatus === 'added' ? '#166534' : '#92400e',
                            border: revStatus === 'revised_rejected' ? '1px solid #93c5fd' : revStatus === 'added' ? '1px solid #86efac' : '1px solid #fcd34d',
                          }}
                        >
                          {revStatus === 'revised_rejected'
                            ? `✏️ Direvisi (Ex-Ditolak): Qty ${parseFloat(item.previous_qty ?? 0).toLocaleString('id-ID')} → ${parseFloat(item.qty ?? 0).toLocaleString('id-ID')}`
                            : revStatus === 'added'
                              ? '➕ Ditambahkan saat Revisi'
                              : `🔄 Diubah saat Revisi: Qty ${parseFloat(item.previous_qty ?? 0).toLocaleString('id-ID')} → ${parseFloat(item.qty ?? 0).toLocaleString('id-ID')}`}
                        </span>
                        {item.previous_reject_note && (
                          <span style={{ fontSize: '0.71rem', color: '#991b1b', fontWeight: 600 }}>
                            (Catatan tolak sebelumnya: &ldquo;{item.previous_reject_note}&rdquo;)
                          </span>
                        )}
                      </div>
                    )}
                    <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: '8px', marginBottom: '4px' }}>
                      <div style={{ fontWeight: 700, fontSize: '0.9rem', color: 'var(--text-main)', flex: 1 }}>
                        {item.product_name}
                      </div>
                      <div style={{ display: 'flex', alignItems: 'center', gap: '6px', flexShrink: 0 }}>
                        {data.type === 'Otorisasi PO' && item.id && (
                          <button
                            type="button"
                            onClick={() => toggleFlagItem(item.id)}
                            style={{
                              display: 'inline-flex',
                              alignItems: 'center',
                              gap: '4px',
                              padding: '4px 8px',
                              borderRadius: '8px',
                              border: isFlagged ? '1px solid #ef4444' : '1px solid rgba(239, 68, 68, 0.35)',
                              background: isFlagged ? '#ef4444' : 'rgba(239, 68, 68, 0.08)',
                              color: isFlagged ? '#ffffff' : '#ef4444',
                              fontSize: '0.72rem',
                              fontWeight: 700,
                              cursor: 'pointer',
                              whiteSpace: 'nowrap',
                            }}
                          >
                            <Flag size={11} />
                            {isFlagged ? 'Ditandai' : 'Tandai'}
                          </button>
                        )}
                        {item.product_id && data.branch_id && (
                          <button
                            type="button"
                            onClick={() => handleOpenStockCard(item.product_id, data.branch_id)}
                            style={{
                              display: 'inline-flex',
                              alignItems: 'center',
                              gap: '4px',
                              padding: '4px 8px',
                              borderRadius: '8px',
                              border: '1px solid rgba(59, 130, 246, 0.35)',
                              background: 'rgba(59, 130, 246, 0.12)',
                              color: '#3b82f6',
                              fontSize: '0.72rem',
                              fontWeight: 700,
                              cursor: 'pointer',
                              whiteSpace: 'nowrap',
                              flexShrink: 0,
                            }}
                          >
                            <History size={12} />
                            Kartu Stok
                          </button>
                        )}
                      </div>
                    </div>
                    {data.type === 'Otorisasi PO' ? (
                      <div>
                        <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '0.82rem', color: 'var(--text-muted)', marginBottom: '4px' }}>
                          <span>
                            Order: <strong style={{ color: (item.qty > item.qty_saran && item.qty_saran > 0) ? '#ef4444' : 'var(--text-main)' }}>{item.qty}</strong>
                            {item.qty_saran !== undefined && (
                              <span style={{ marginLeft: '4px', color: '#059669' }}>(Saran: {item.qty_saran})</span>
                            )}
                          </span>
                          <strong style={{ color: '#10b981' }}>Rp {parseFloat(item.subtotal).toLocaleString('id-ID')}</strong>
                        </div>
                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '6px', alignItems: 'center', fontSize: '0.75rem', color: 'var(--text-muted)' }}>
                          <span>Stok: <strong>{item.current_stock ?? 0}</strong></span>
                          <span>Jual 30hr: <strong>{item.avg_sales_per_month ?? 0}</strong>/bln</span>
                          {item.carton_text && (
                            <span style={{ fontSize: '0.68rem', fontWeight: 700, padding: '1px 6px', borderRadius: '5px', background: 'rgba(16, 185, 129, 0.14)', color: '#059669', border: '1px solid rgba(16, 185, 129, 0.3)' }}>
                              📦 {item.carton_text}
                            </span>
                          )}
                          {item.on_order_qty > 0 && (
                            <span style={{ fontSize: '0.68rem', fontWeight: 700, padding: '1px 6px', borderRadius: '5px', background: 'rgba(245, 158, 11, 0.14)', color: '#d97706', border: '1px solid rgba(245, 158, 11, 0.3)' }}>
                              🚚 PO Jalan: {item.on_order_qty}
                            </span>
                          )}
                          {item.last_return && !item.is_empty_due_to_return && (
                            <span style={{ fontSize: '0.68rem', fontWeight: 700, padding: '1px 6px', borderRadius: '5px', background: 'rgba(239, 68, 68, 0.12)', color: '#dc2626', border: '1px solid rgba(239, 68, 68, 0.25)' }}>
                              ↩️ Retur: {item.last_return.qty} pcs ({item.last_return.days_ago} hr lalu)
                            </span>
                          )}
                        </div>
                        {item.is_empty_due_to_return && (
                          <div style={{ marginTop: '5px', fontSize: '0.72rem', fontWeight: 700, color: '#9f1239', background: '#ffe4e6', border: '1px solid #fecdd3', padding: '3px 7px', borderRadius: '6px' }}>
                            ⚠️ Habis via Retur ({item.last_return?.days_ago ?? 0} hr lalu) — Disarankan Discontinue
                          </div>
                        )}
                        {!item.is_empty_due_to_return && item.is_slow_moving_alert && (
                          <div style={{ marginTop: '5px', fontSize: '0.72rem', fontWeight: 600, color: '#92400e', background: '#fef3c7', border: '1px solid #fde68a', padding: '3px 7px', borderRadius: '6px' }}>
                            ℹ️ Slow Moving (90hr: {item.sales_90d ?? 0}{item.sales_180d !== null && item.sales_180d !== undefined ? ` • 6 Bln: ${item.sales_180d} pcs` : ''}{item.last_sale_date ? ` • Jual terakhir: ${item.last_sale_date}` : ''})
                          </div>
                        )}
                        {!item.is_empty_due_to_return && !item.is_slow_moving_alert && item.is_oos_with_history && (
                          <div style={{ marginTop: '5px', fontSize: '0.72rem', fontWeight: 600, color: '#92400e', background: '#fef3c7', border: '1px solid #fde68a', padding: '3px 7px', borderRadius: '6px' }}>
                            ℹ️ {item.last_sale_date ? `Kosong sejak ${item.last_sale_date} (${item.days_since_last_sale ?? 0} hr lalu)` : 'Pasokan Macet'} • 90hr: {item.sales_90d ?? 0}{item.sales_180d !== null && item.sales_180d !== undefined ? ` • 6 Bln: ${item.sales_180d} pcs` : ''}
                          </div>
                        )}
                        {item.over_order_reason && (
                          <div style={{ marginTop: '4px', fontSize: '0.74rem', color: '#d97706', background: 'rgba(245, 158, 11, 0.1)', border: '1px solid rgba(245, 158, 11, 0.2)', padding: '2px 7px', borderRadius: '6px', fontWeight: 600 }}>
                            ↳ 💡 {item.over_order_reason}
                          </div>
                        )}
                      </div>
                    ) : (
                      <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '0.82rem', color: 'var(--text-muted)' }}>
                        <span>Stok: {item.old_qty} &rarr; {item.new_qty}</span>
                        <strong style={{ color: item.diff < 0 ? '#ef4444' : '#10b981' }}>
                          {item.diff > 0 ? '+' : ''}{item.diff}
                        </strong>
                      </div>
                    )}
                  </div>
                  );
                })}
              </div>

              <div style={{ display: 'flex', gap: '0.75rem', marginTop: '0.5rem' }}>
                <button
                  onClick={() => onReject(data.id, flaggedItemIds)}
                  style={{
                    flex: 1,
                    padding: '0.85rem',
                    borderRadius: '14px',
                    border: '1px solid #ef4444',
                    background: 'rgba(239, 68, 68, 0.1)',
                    color: '#ef4444',
                    fontWeight: 800,
                    fontSize: '0.9rem',
                    cursor: 'pointer'
                  }}
                >
                  {flaggedItemIds.length > 0 ? `Tolak (${flaggedItemIds.length} Item Ditandai)` : 'Tolak Dokumen'}
                </button>
                <button
                  onClick={() => onApprove(data.id)}
                  style={{
                    flex: 1,
                    padding: '0.85rem',
                    borderRadius: '14px',
                    border: 'none',
                    background: '#10b981',
                    color: 'white',
                    fontWeight: 800,
                    fontSize: '0.9rem',
                    cursor: 'pointer'
                  }}
                >
                  Setujui Dokumen
                </button>
              </div>
            </div>
          ) : null}
        </div>
      </div>

      {/* Kartu Stok Modal Sheet */}
      {stockCardOpen && (
        <div
          style={{
            position: 'fixed',
            inset: 0,
            background: 'rgba(0,0,0,0.76)',
            zIndex: 100001,
            display: 'flex',
            justifyContent: 'center',
            alignItems: 'flex-end',
          }}
          onClick={() => setStockCardOpen(false)}
        >
          <div
            className="pwa-card"
            style={{
              width: '100%',
              maxWidth: '500px',
              maxHeight: '88vh',
              overflowY: 'auto',
              borderBottomLeftRadius: 0,
              borderBottomRightRadius: 0,
              padding: '1.25rem',
            }}
            onClick={(e) => e.stopPropagation()}
          >
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', borderBottom: '1px solid var(--border-light)', paddingBottom: '0.7rem', marginBottom: '0.85rem' }}>
              <div style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
                <History size={18} color="#3b82f6" />
                <h4 style={{ margin: 0, fontSize: '1rem', fontWeight: 800, color: 'var(--text-main)' }}>
                  Kartu Stok Cabang
                </h4>
              </div>
              <button
                type="button"
                onClick={() => setStockCardOpen(false)}
                style={{ background: 'none', border: 'none', color: 'var(--text-muted)', cursor: 'pointer' }}
              >
                <X size={20} />
              </button>
            </div>

            {stockCardLoading ? (
              <div style={{ textAlign: 'center', padding: '2rem', color: 'var(--text-muted)', fontSize: '0.85rem' }}>
                Memuat riwayat kartu stok...
              </div>
            ) : stockCardError ? (
              <div style={{ padding: '0.85rem', borderRadius: '10px', background: 'rgba(239,68,68,0.12)', color: '#ef4444', fontSize: '0.83rem', fontWeight: 600 }}>
                {stockCardError}
              </div>
            ) : stockCardData ? (
              <div style={{ display: 'flex', flexDirection: 'column', gap: '0.85rem' }}>
                <div style={{ fontSize: '0.82rem', color: 'var(--text-muted)' }}>
                  <div style={{ fontWeight: 800, fontSize: '0.95rem', color: 'var(--text-main)' }}>
                    {stockCardData.product?.name}
                  </div>
                  <div style={{ fontFamily: 'monospace', marginTop: '2px' }}>
                    {stockCardData.product?.sku} {stockCardData.product?.barcode ? `/ ${stockCardData.product.barcode}` : ''}
                  </div>
                  <div style={{ marginTop: '4px' }}>
                    Cabang: <strong style={{ color: '#3b82f6' }}>{stockCardData.branch?.name}</strong>
                  </div>
                </div>

                {stockCardData.stock && (
                  <div style={{ display: 'grid', gridTemplateColumns: 'repeat(3, 1fr)', gap: '8px' }}>
                    <div style={{ padding: '8px', borderRadius: '10px', background: 'rgba(16,185,129,0.1)', textAlign: 'center' }}>
                      <div style={{ fontSize: '0.68rem', color: 'var(--text-muted)', fontWeight: 700 }}>LAYAK JUAL</div>
                      <div style={{ fontSize: '0.95rem', fontWeight: 800, color: '#10b981' }}>{stockCardData.stock.salable_quantity}</div>
                    </div>
                    <div style={{ padding: '8px', borderRadius: '10px', background: 'rgba(245,158,11,0.1)', textAlign: 'center' }}>
                      <div style={{ fontSize: '0.68rem', color: 'var(--text-muted)', fontWeight: 700 }}>BS / KARANTINA</div>
                      <div style={{ fontSize: '0.95rem', fontWeight: 800, color: '#f59e0b' }}>{stockCardData.stock.quantity_damaged}</div>
                    </div>
                    <div style={{ padding: '8px', borderRadius: '10px', background: 'rgba(59,130,246,0.1)', textAlign: 'center' }}>
                      <div style={{ fontSize: '0.68rem', color: 'var(--text-muted)', fontWeight: 700 }}>TOTAL FISIK</div>
                      <div style={{ fontSize: '0.95rem', fontWeight: 800, color: '#3b82f6' }}>{stockCardData.stock.quantity_on_hand}</div>
                    </div>
                  </div>
                )}

                <div style={{ display: 'flex', flexDirection: 'column', gap: '6px' }}>
                  <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                    <div style={{ fontSize: '0.75rem', fontWeight: 700, color: 'var(--text-muted)', textTransform: 'uppercase' }}>
                      Riwayat Mutasi ({stockCardData.pagination?.total ?? stockCardData.logs?.length ?? 0})
                    </div>
                    {stockCardData.pagination && stockCardData.pagination.last_page > 1 && (
                      <div style={{ fontSize: '0.73rem', color: 'var(--text-muted)', fontWeight: 600 }}>
                        Hal {stockCardData.pagination.current_page} / {stockCardData.pagination.last_page}
                      </div>
                    )}
                  </div>
                  {(!stockCardData.logs || stockCardData.logs.length === 0) ? (
                    <div style={{ padding: '1.25rem', textAlign: 'center', color: 'var(--text-muted)', fontSize: '0.82rem' }}>
                      Belum ada riwayat kartu stok di cabang ini.
                    </div>
                  ) : (
                    stockCardData.logs.map((log) => {
                      const isIn = Number(log.quantity_change) > 0;
                      const isOut = Number(log.quantity_change) < 0;
                      return (
                        <div
                          key={log.id}
                          style={{
                            padding: '8px 10px',
                            borderRadius: '10px',
                            border: '1px solid var(--border-light)',
                            background: 'rgba(255,255,255,0.03)',
                            fontSize: '0.78rem',
                          }}
                        >
                          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '6px' }}>
                            <span style={{ fontWeight: 700, color: 'var(--text-main)' }}>{log.log_type}</span>
                            <span style={{ fontSize: '0.72rem', color: 'var(--text-muted)' }}>{log.date}</span>
                          </div>
                          <div style={{ fontFamily: 'monospace', fontSize: '0.72rem', color: '#3b82f6', marginTop: '2px' }}>
                            {log.doc_number || '-'}
                          </div>
                          {(log.reason_code || log.notes) && (
                            <div style={{ fontSize: '0.73rem', color: 'var(--text-muted)', marginTop: '2px' }}>
                              {[log.reason_code, log.notes].filter(Boolean).join(' - ')}
                            </div>
                          )}
                          <div style={{ display: 'flex', justifyContent: 'space-between', marginTop: '5px', paddingTop: '4px', borderTop: '1px dashed var(--border-light)', fontSize: '0.75rem' }}>
                            <span style={{ color: 'var(--text-muted)' }}>Awal: <strong>{log.quantity_before}</strong></span>
                            <span style={{ fontWeight: 800, color: isIn ? '#10b981' : isOut ? '#ef4444' : 'var(--text-main)' }}>
                              {isIn ? `+${log.quantity_change}` : log.quantity_change}
                            </span>
                            <span style={{ color: 'var(--text-main)' }}>Akhir: <strong>{log.quantity_after}</strong></span>
                          </div>
                        </div>
                      );
                    })
                  )}

                  {stockCardData.pagination && stockCardData.pagination.last_page > 1 && (
                    <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px', marginTop: '8px', paddingTop: '8px', borderTop: '1px solid var(--border-light)' }}>
                      <button
                        type="button"
                        disabled={stockCardLoading || stockCardData.pagination.current_page <= 1}
                        onClick={() => fetchStockCardPage(stockCardParams.productId, stockCardParams.branchId, stockCardData.pagination.current_page - 1)}
                        style={{
                          display: 'inline-flex',
                          alignItems: 'center',
                          gap: '4px',
                          padding: '7px 12px',
                          borderRadius: '10px',
                          border: '1px solid var(--border-light)',
                          background: 'rgba(255,255,255,0.05)',
                          color: stockCardData.pagination.current_page <= 1 ? 'var(--text-muted)' : 'var(--text-main)',
                          opacity: stockCardData.pagination.current_page <= 1 ? 0.45 : 1,
                          fontSize: '0.78rem',
                          fontWeight: 700,
                          cursor: stockCardData.pagination.current_page <= 1 ? 'not-allowed' : 'pointer',
                        }}
                      >
                        <ChevronLeft size={15} /> Sebelumnya
                      </button>

                      <span style={{ fontSize: '0.78rem', fontWeight: 700, color: 'var(--text-muted)' }}>
                        {stockCardData.pagination.current_page} / {stockCardData.pagination.last_page}
                      </span>

                      <button
                        type="button"
                        disabled={stockCardLoading || stockCardData.pagination.current_page >= stockCardData.pagination.last_page}
                        onClick={() => fetchStockCardPage(stockCardParams.productId, stockCardParams.branchId, stockCardData.pagination.current_page + 1)}
                        style={{
                          display: 'inline-flex',
                          alignItems: 'center',
                          gap: '4px',
                          padding: '7px 12px',
                          borderRadius: '10px',
                          border: '1px solid var(--border-light)',
                          background: 'rgba(255,255,255,0.05)',
                          color: stockCardData.pagination.current_page >= stockCardData.pagination.last_page ? 'var(--text-muted)' : 'var(--text-main)',
                          opacity: stockCardData.pagination.current_page >= stockCardData.pagination.last_page ? 0.45 : 1,
                          fontSize: '0.78rem',
                          fontWeight: 700,
                          cursor: stockCardData.pagination.current_page >= stockCardData.pagination.last_page ? 'not-allowed' : 'pointer',
                        }}
                      >
                        Berikutnya <ChevronRight size={15} />
                      </button>
                    </div>
                  )}
                </div>
              </div>
            ) : null}
          </div>
        </div>
      )}
    </>,
    document.body
  );
}
