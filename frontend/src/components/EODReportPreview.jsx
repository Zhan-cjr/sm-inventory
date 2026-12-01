import React from 'react';
import { Printer, LogOut } from 'lucide-react';
import { isAndroidPosApp, printNativeRawText } from '../utils/posPrinterBridge';

export const EODReportPreview = ({ eodData, branchSettings, autoPrintSettings, onPrint, onClose }) => {
  if (!eodData) return null;

  const [countdown, setCountdown] = React.useState(45);

  const getResolvedPrinterSettings = () => {
    let stored = {};
    try {
      stored = JSON.parse(localStorage.getItem('pos_printer_settings') || '{}') || {};
    } catch (e) {
      stored = {};
    }
    return {
      ...stored,
      ...(autoPrintSettings || {})
    };
  };

  React.useEffect(() => {
    const timer = setInterval(() => {
      setCountdown(prev => {
        if (prev <= 1) {
          clearInterval(timer);
          if (onClose) onClose();
          return 0;
        }
        return prev - 1;
      });
    }, 1000);
    return () => clearInterval(timer);
  }, [onClose]);

  const getReportText = () => {
    const settings = getResolvedPrinterSettings();
    const columns = Math.max(24, parseInt(settings?.columns, 10) || 32);
    const divider = '-'.repeat(columns);

    const pad = (str, len) => {
      str = String(str ?? '');
      if (str.length >= len) return str.substring(0, len);
      return str + ' '.repeat(len - str.length);
    };

    const center = (str, len) => {
      str = String(str ?? '');
      if (str.length >= len) return str.substring(0, len);
      const left = Math.floor((len - str.length) / 2);
      const right = len - str.length - left;
      return ' '.repeat(left) + str + ' '.repeat(right);
    };

    const wrapAndCenter = (str, len) => {
      const out = [];
      let remaining = String(str ?? '').trim();
      while (remaining.length > 0) {
        if (remaining.length <= len) {
          out.push(center(remaining, len));
          break;
        }
        let breakPoint = remaining.lastIndexOf(' ', len);
        if (breakPoint <= 0) breakPoint = len;
        out.push(center(remaining.substring(0, breakPoint).trim(), len));
        remaining = remaining.substring(breakPoint).trim();
      }
      return out;
    };

    const formatRow = (label, val) => {
      const numVal = parseFloat(val);
      const valStr = (!isNaN(numVal) && val !== '' && val !== null)
        ? numVal.toLocaleString('id-ID')
        : String(val ?? '');
      const maxLabelLen = Math.max(4, columns - valStr.length - 1);
      const safeLabel = String(label ?? '').length > maxLabelLen
        ? String(label ?? '').substring(0, maxLabelLen)
        : String(label ?? '');
      const space = Math.max(1, columns - safeLabel.length - valStr.length);
      return safeLabel + ' '.repeat(space) + valStr;
    };

    const formatDateTime = (dt) => {
      if (!dt) return '-';
      const d = new Date(dt);
      if (isNaN(d.getTime())) return String(dt);
      return d.toLocaleString('id-ID', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
      });
    };

    const orgName = eodData.branch?.organization?.name || 'TOSERBA SELAMAT';
    const branchName = eodData.branch?.name || 'Cabang Utama';
    const branchAddress = eodData.branch?.address || '';

    const formatPlaceholder = (lineText) => {
      if (!lineText) return '';
      let result = lineText
        .replace(/{org_name}/g, orgName)
        .replace(/{branch_name}/g, branchName)
        .replace(/{branch_address}/g, branchAddress);
      if (result.includes('{branch_phone}')) {
        const phone = branchSettings?.phone || eodData.branch?.phone || '';
        result = phone
          ? result.replace(/{branch_phone}/g, phone)
          : result.replace(/Telp:\s*{branch_phone}/i, '').replace(/{branch_phone}/g, '').trim();
      }
      return result;
    };

    const lines = [];
    const headerLines = [];
    for (let i = 1; i <= 4; i++) {
      const textVal = branchSettings?.[`receipt_header_line${i}`];
      if (textVal) {
        const formatted = formatPlaceholder(textVal);
        if (formatted.trim()) headerLines.push(formatted);
      }
    }

    if (headerLines.length === 0) {
      lines.push(...wrapAndCenter(orgName, columns));
      lines.push(...wrapAndCenter(branchName, columns));
      if (branchAddress) {
        lines.push(...wrapAndCenter(branchAddress, columns));
      }
    } else {
      headerLines.forEach(text => {
        lines.push(...wrapAndCenter(text, columns));
      });
    }
    lines.push(divider);

    lines.push(center('LAPORAN END OF DAY', columns));
    lines.push(divider);
    lines.push(pad(`Kasir  : ${eodData.user?.name || 'Unknown'}`, columns));
    lines.push(pad(`Kassa  : ${eodData.terminal?.name || 'Unknown'}`, columns));
    lines.push(pad(`Shift  : ${eodData.shift_name || '-'}`, columns));
    lines.push(pad(`Mulai  : ${formatDateTime(eodData.start_time)}`, columns));
    lines.push(pad(`Selesai: ${formatDateTime(eodData.end_time)}`, columns));
    lines.push(divider);

    lines.push(formatRow('Modal Awal', eodData.starting_cash));
    lines.push(formatRow('Penjualan Tunai', eodData.total_cash_sales));
    const nonCashTotal = (Number(eodData.total_card_sales) || 0) + (Number(eodData.total_voucher_sales) || 0);
    lines.push(formatRow('Penjualan Non-Tunai', nonCashTotal));
    if ((eodData.total_cash_returns || 0) > 0) {
      lines.push(formatRow('Retur Tunai', `-${eodData.total_cash_returns}`));
    }
    if ((eodData.total_card_returns || 0) > 0) {
      lines.push(formatRow('Retur Non-Tunai', `-${eodData.total_card_returns}`));
    }

    if (eodData.card_sales_by_bank && eodData.card_sales_by_bank.length > 0) {
      eodData.card_sales_by_bank.forEach(b => {
        lines.push(formatRow(`  - ${b.name}`, b.total_amount));
      });
    } else {
      lines.push(formatRow('  - Rincian Bank', 0));
    }

    if ((eodData.total_voucher_sales || 0) > 0) {
      lines.push(formatRow('  - Voucher', eodData.total_voucher_sales));
    }

    lines.push(formatRow('Kas Masuk', eodData.total_cash_in || 0));
    lines.push(formatRow('Kas Keluar', eodData.total_cash_out || 0));
    lines.push(divider);

    lines.push(center('POTONGAN & DISKON', columns));
    const dDetails = eodData.discount_details || { manual_discount: 0, promo_discount: 0, point_deduction: 0 };
    lines.push(formatRow('Diskon Manual', dDetails.manual_discount));
    lines.push(formatRow('Diskon Promo', dDetails.promo_discount));
    lines.push(formatRow('Poin Member', dDetails.point_deduction));
    lines.push(divider);

    const totalSales = (Number(eodData.total_cash_sales) || 0) + nonCashTotal;
    lines.push(formatRow('TOTAL PENJUALAN', totalSales));
    lines.push(formatRow('EXPECTED CASH', eodData.expected_cash));
    lines.push(formatRow('ACTUAL CASH', eodData.actual_cash));
    lines.push(formatRow('SELISIH', eodData.difference));
    lines.push(divider);

    const itemDescLen = Math.max(15, columns - 6);
    if (eodData.cash_movements && eodData.cash_movements.length > 0) {
      lines.push(center('DETAIL KAS', columns));
      eodData.cash_movements.forEach(m => {
        const desc = String(m.description || '').substring(0, itemDescLen);
        lines.push(pad(`${m.type === 'CASH_IN' ? '[IN] ' : '[OUT]'}${desc}`, columns));
        lines.push(formatRow('', m.amount));
      });
      lines.push(divider);
    }

    lines.push(center('DETAIL RETUR', columns));
    if (eodData.returns_detail && eodData.returns_detail.length > 0) {
      eodData.returns_detail.forEach(r => {
        const pName = String(r.product_name || '').substring(0, itemDescLen);
        lines.push(pad(`${r.quantity}x ${pName}`, columns));
        lines.push(formatRow('', r.total));
      });
    } else {
      lines.push(center('Tidak ada retur', columns));
    }
    lines.push(divider);

    lines.push(center('Tanda Tangan', columns));
    lines.push('');
    lines.push('');
    lines.push('');
    lines.push(center('(.......................)', columns));
    lines.push(center('Kasir / SPV', columns));

    return lines.join('\n');
  };

  const executeGraphicPrint = () => {
    const settings = getResolvedPrinterSettings();
    if (window.electronAPI) {
      let css = '';
      try {
        css = Array.from(document.styleSheets)
          .map(styleSheet => {
            try { return Array.from(styleSheet.cssRules).map(rule => rule.cssText).join(''); }
            catch (e) { return ''; }
          }).join('\n');
      } catch (e) {}

      const receiptHtml = document.getElementById('printable-eod').outerHTML;
      const fullHtml = `<html><head><style>${css}</style></head><body style="background: white;">${receiptHtml}</body></html>`;
      window.electronAPI.silentPrint(fullHtml, settings?.printerName);
      if (onClose) onClose();
    } else if (isAndroidPosApp()) {
      handlePrintRawText();
    } else {
      if (onPrint) onPrint();
      setTimeout(() => {
        if (onClose) onClose();
      }, 1000);
    }
  };

  const handlePrintRawText = () => {
    const settings = getResolvedPrinterSettings();
    const feedLines = Math.max(0, parseInt(settings?.feedLines ?? 4, 10) || 0);
    const feedStr = Array.from({ length: feedLines }, () => '\n ').join('');
    const rawText = getReportText() + feedStr + '\n';

    if ((window.electronAPI && window.electronAPI.printRaw) || isAndroidPosApp()) {
      printNativeRawText(rawText, settings?.printerName).then(() => {
        if (onClose) onClose();
      });
    } else {
      const htmlString = '<html><head><title>EOD Report</title><style>@page { margin: 0; } body { margin: 0; padding: 0 0 0 12mm; font-family: monospace; font-size: 11px; font-weight: bold; line-height: 1.1; background-color: white; color: black; } pre { margin: 0; padding: 0; white-space: pre-wrap; word-break: break-all; }</style></head><body><pre>' + rawText + '</pre></body></html>';

      if (window.electronAPI) {
        window.electronAPI.silentPrint(htmlString, settings?.printerName);
        if (onClose) onClose();
      } else {
        const iframe = document.createElement('iframe');
        iframe.style.position = 'absolute';
        iframe.style.width = '0px';
        iframe.style.height = '0px';
        iframe.style.border = 'none';
        document.body.appendChild(iframe);

        const doc = iframe.contentWindow.document || iframe.contentDocument;
        doc.open();
        doc.write(htmlString);
        doc.close();

        setTimeout(() => {
          iframe.contentWindow.focus();
          iframe.contentWindow.print();

          setTimeout(() => {
            document.body.removeChild(iframe);
            if (onClose) onClose();
          }, 1000);
        }, 500);
      }
    }
  };

  return (
    <div className="change-modal-overlay">
      <div className="receipt-preview-card fade-in" style={{ width: '380px', maxWidth: '90%' }}>
        <header className="receipt-preview-header">
          <h3>Laporan End of Day</h3>
        </header>

        <div className="receipt-paper" id="printable-eod" style={{ minHeight: '400px', padding: '15px' }}>
          <pre style={{ margin: 0, padding: 0, whiteSpace: 'pre-wrap', fontFamily: 'monospace', fontSize: '13px', lineHeight: '1.2' }}>
            {getReportText()}
          </pre>
        </div>

        <footer className="receipt-preview-footer" style={{ display: 'flex', gap: '10px', flexWrap: 'wrap' }}>
          <button className="btn-print-now" onClick={executeGraphicPrint} style={{ flex: 1, minWidth: '45%' }}>
            <Printer size={18} /> CETAK GRAFIS
          </button>
          <button className="btn-print-now" onClick={handlePrintRawText} style={{ flex: 1, minWidth: '45%', backgroundColor: '#0284c7' }}>
            <Printer size={18} /> CETAK TEKS (ESC/POS)
          </button>
          <button className="btn-danger" onClick={onClose} style={{ flex: '1 1 100%', padding: '0.75rem', borderRadius: '8px', display: 'flex', justifyContent: 'center', alignItems: 'center', gap: '5px', fontWeight: 'bold' }}>
            <LogOut size={18} /> SELESAI & LOGOUT KASIR ({countdown}s)
          </button>
        </footer>
      </div>
    </div>
  );
};
