import React, { useState, useEffect } from 'react';

export const DigitalProductModal = ({
  isOpen,
  onClose,
  pendingDigitalProduct,
  customerNoInput,
  setCustomerNoInput,
  onSubmit
}) => {
  const [inquiryLoading, setInquiryLoading] = useState(false);
  const [inquiryError, setInquiryError] = useState(null);
  const [inquiryResult, setInquiryResult] = useState(null);

  const isInqPay = pendingDigitalProduct?.product?.ppob_trx_type === 'inq_pay';

  useEffect(() => {
    setInquiryResult(null);
    setInquiryError(null);
    setInquiryLoading(false);
  }, [isOpen, pendingDigitalProduct]);

  if (!isOpen) return null;

  const formatRp = (val) => new Intl.NumberFormat('id-ID').format(Number(val || 0));

  const handleInquiry = async (e) => {
    e.preventDefault();
    if (!customerNoInput.trim()) {
      setInquiryError('Nomor Tujuan / Kode Bayar harus diisi.');
      return;
    }

    setInquiryLoading(true);
    setInquiryError(null);

    try {
      const token = localStorage.getItem('pos_token') || '';
      const branchCode = localStorage.getItem('pos_device_branch_code') || 'SMI';
      const preGeneratedRefId = `${branchCode}-${Math.random().toString(36).substring(2, 8).toUpperCase()}`;
      const res = await fetch('/api/v1/ppob/inquiry', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'Authorization': `Bearer ${token}`,
        },
        body: JSON.stringify({
          product_id: pendingDigitalProduct?.product?.id,
          customer_no: customerNoInput.trim(),
          ref_id: preGeneratedRefId,
        }),
      });

      const json = await res.json();
      if (!res.ok || !json.success) {
        setInquiryError(json.message || 'Gagal melakukan cek paket (Inquiry).');
        setInquiryResult(null);
      } else {
        setInquiryResult(json.data);
      }
    } catch (err) {
      setInquiryError('Koneksi gagal saat menghubungi server untuk Inquiry.');
    } finally {
      setInquiryLoading(false);
    }
  };

  const handleFormSubmit = (e) => {
    if (!isInqPay) {
      onSubmit(e);
      return;
    }

    if (!inquiryResult) {
      handleInquiry(e);
      return;
    }

    onSubmit(e, inquiryResult);
  };

  return (
    <div className="change-modal-overlay fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-[9999]" style={{ position: 'fixed', top: 0, left: 0, width: '100vw', height: '100vh', backgroundColor: 'rgba(0,0,0,0.5)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex: 9999 }}>
      <div className="bg-white p-6 rounded-lg shadow-xl w-full max-w-sm" style={{ backgroundColor: 'white', padding: '20px', borderRadius: '8px', width: '420px', maxWidth: '95vw' }}>
        <h3 className="text-lg font-bold mb-4" style={{ marginBottom: '12px', color: 'black' }}>
          {isInqPay ? 'Cek Paket / Tagihan (Inquiry)' : 'Input Data Tujuan'}
        </h3>
        <p className="text-sm text-gray-600 mb-4" style={{ marginBottom: '14px', color: 'black' }}>
          {isInqPay
            ? <>Masukkan Nomor HP / Kode Bayar untuk produk <b>{pendingDigitalProduct?.product?.name}</b></>
            : <>Masukkan Nomor HP / ID Pelanggan untuk produk digital <b>{pendingDigitalProduct?.product?.name}</b></>}
        </p>
        <form onSubmit={handleFormSubmit}>
          <input
            type="text"
            autoFocus
            disabled={inquiryLoading}
            className="w-full border p-2 rounded mb-4 focus:ring-2 focus:ring-blue-500"
            style={{ width: '100%', padding: '10px', marginBottom: '12px', border: '1px solid #ccc', borderRadius: '4px', color: 'black' }}
            placeholder={isInqPay ? 'Misal: 081381363573 / Kode Bayar' : 'Misal: 081234567890'}
            value={customerNoInput}
            onChange={(e) => {
              setCustomerNoInput(e.target.value);
              if (inquiryResult) setInquiryResult(null);
              if (inquiryError) setInquiryError(null);
            }}
            onKeyDown={(e) => {
              if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                onClose();
              }
            }}
          />

          {inquiryError && (
            <div style={{ padding: '8px 10px', marginBottom: '12px', backgroundColor: '#fee2e2', color: '#b91c1c', borderRadius: '4px', fontSize: '13px' }}>
              {inquiryError}
            </div>
          )}

          {isInqPay && inquiryResult && (
            <div style={{ padding: '12px', marginBottom: '14px', backgroundColor: '#f8fafc', border: '1px solid #cbd5e1', borderRadius: '6px', color: '#0f172a', fontSize: '13px' }}>
              <div style={{ fontWeight: 'bold', marginBottom: '6px', color: '#1e40af' }}>Detail Hasil Inquiry</div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: '4px' }}>
                <span>No. Tujuan:</span>
                <b>{inquiryResult.target_no}</b>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: '4px', gap: '8px' }}>
                <span>Paket:</span>
                <b style={{ textAlign: 'right' }}>{inquiryResult.product_name}</b>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: '4px' }}>
                <span>Harga Paket:</span>
                <span>Rp {formatRp(inquiryResult.base_price)}</span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: '6px' }}>
                <span>Biaya Admin:</span>
                <span>Rp {formatRp(inquiryResult.admin_fee)}</span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', borderTop: '1px dashed #cbd5e1', paddingTop: '6px', fontSize: '15px', fontWeight: 'bold', color: '#047857' }}>
                <span>Total Bayar:</span>
                <span>Rp {formatRp(inquiryResult.selling_price)}</span>
              </div>
            </div>
          )}

          <div className="flex justify-end gap-2" style={{ display: 'flex', justifyContent: 'flex-end', gap: '10px' }}>
            <button
              type="button"
              disabled={inquiryLoading}
              style={{ padding: '8px 16px', backgroundColor: '#e5e7eb', color: '#111827', border: 'none', borderRadius: '4px', cursor: 'pointer' }}
              onClick={onClose}
            >
              Batal
            </button>
            <button
              type="submit"
              disabled={inquiryLoading}
              style={{
                padding: '8px 16px',
                backgroundColor: isInqPay && inquiryResult ? '#059669' : '#2563eb',
                color: 'white',
                border: 'none',
                borderRadius: '4px',
                cursor: inquiryLoading ? 'wait' : 'pointer',
                opacity: inquiryLoading ? 0.7 : 1,
              }}
            >
              {inquiryLoading
                ? 'Mengecek...'
                : (isInqPay ? (inquiryResult ? 'Tambah ke Keranjang' : 'Cek Paket') : 'Lanjut')}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
};
