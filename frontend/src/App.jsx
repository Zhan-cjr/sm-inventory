import React, { useState, useEffect, Suspense, lazy } from 'react';
import { BrowserRouter as Router, Routes, Route, Navigate } from 'react-router-dom';
import { POSTransaction } from './components/POSTransaction';
import { Login } from './components/Login';
import { PwaAdminLogin } from './components/Mobile/PwaAdminLogin';
import { isRealMobileDevice } from './utils/deviceHelper';
import { isAndroidPosApp } from './utils/posPrinterBridge';
import './index.css';

// Code splitting (Lazy loading) for non-critical initial chunks
const BIDashboard = lazy(() => import('./components/BIDashboard').then(m => ({ default: m.BIDashboard })));
const MobileLayout = lazy(() => import('./components/Mobile/MobileLayout').then(m => ({ default: m.MobileLayout })));
const MobileAuthQueue = lazy(() => import('./components/Mobile/MobileAuthQueue').then(m => ({ default: m.MobileAuthQueue })));
const MobileEcommerceQueue = lazy(() => import('./components/Mobile/MobileEcommerceQueue').then(m => ({ default: m.MobileEcommerceQueue })));
const MobileDashboard = lazy(() => import('./components/Mobile/MobileDashboard').then(m => ({ default: m.MobileDashboard })));
const MobileProductScanner = lazy(() => import('./components/Mobile/MobileProductScanner').then(m => ({ default: m.MobileProductScanner })));
const MobileSuggestedOrders = lazy(() => import('./components/Mobile/MobileSuggestedOrders').then(m => ({ default: m.MobileSuggestedOrders })));
const MobileStockAudit = lazy(() => import('./components/Mobile/MobileStockAudit').then(m => ({ default: m.MobileStockAudit })));
const MobileWarehouseCheck = lazy(() => import('./components/Mobile/MobileWarehouseCheck').then(m => ({ default: m.MobileWarehouseCheck })));

const PageLoader = () => (
  <div style={{ height: '100vh', display: 'flex', alignItems: 'center', justifyContent: 'center', background: 'var(--bg-dark, #0f172a)', color: 'var(--text-main, #fff)' }}>
    <div style={{ textAlign: 'center' }}>
      <div style={{ width: 36, height: 36, border: '3px solid rgba(59, 130, 246, 0.2)', borderTopColor: '#3b82f6', borderRadius: '50%', margin: '0 auto 0.75rem', animation: 'spin 0.8s linear infinite' }} />
      <p style={{ fontSize: '0.9rem', color: 'var(--text-muted, #94a3b8)' }}>Memuat Halaman...</p>
    </div>
  </div>
);

// Interceptor global fetch untuk otomatis menyertakan header X-Device-UUID di semua request API v1
const originalFetch = window.fetch;
window.fetch = async function (url, options = {}) {
  const deviceUuid = localStorage.getItem('pos_device_uuid');
  if (deviceUuid && url.toString().includes('/api/v1/')) {
    options.headers = options.headers || {};
    if (options.headers instanceof Headers) {
      options.headers.set('X-Device-UUID', deviceUuid);
    } else if (Array.isArray(options.headers)) {
      options.headers.push(['X-Device-UUID', deviceUuid]);
    } else {
      options.headers['X-Device-UUID'] = deviceUuid;
    }
  }
  return originalFetch(url, options);
};

function App() {
  const [token, setToken] = useState(localStorage.getItem('pos_token') || null);
  const [user, setUser] = useState(() => {
    try {
      const val = localStorage.getItem('pos_user');
      return val && val !== 'undefined' ? JSON.parse(val) : null;
    } catch (e) {
      return null;
    }
  });

  // States for Device Authorization
  const [deviceUuid, setDeviceUuid] = useState(localStorage.getItem('pos_device_uuid') || null);
  const [deviceStatus, setDeviceStatus] = useState(() => {
    const cached = localStorage.getItem('pos_device_status');
    return cached === 'APPROVED' ? 'approved' : (cached === 'BLOCKED' ? 'blocked' : 'checking');
  });
  const [deviceInfo, setDeviceInfo] = useState(() => {
    if (localStorage.getItem('pos_device_status') === 'APPROVED') {
      return {
        branchId: localStorage.getItem('pos_device_branch_id'),
        branchName: localStorage.getItem('pos_device_branch_name'),
        branchCode: localStorage.getItem('pos_device_branch_code'),
        branchAddress: localStorage.getItem('pos_device_branch_address') || '',
        terminalId: localStorage.getItem('pos_device_terminal_id'),
        terminalName: localStorage.getItem('pos_device_terminal_name'),
        deviceMode: localStorage.getItem('pos_device_mode') || 'AUTO'
      };
    }
    return null;
  });
  const [deviceError, setDeviceError] = useState(null); // Branch mismatch error messages
  const [copied, setCopied] = useState(false);

  const [isMobileDevice, setIsMobileDevice] = useState(() => isRealMobileDevice());

  useEffect(() => {
    const handleResize = () => setIsMobileDevice(isRealMobileDevice());
    window.addEventListener('resize', handleResize);
    return () => window.removeEventListener('resize', handleResize);
  }, []);

  // Apply initial theme
  useEffect(() => {
    const savedTheme = localStorage.getItem('pos_theme') || 'dark';
    document.documentElement.setAttribute('data-theme', savedTheme);
  }, []);

  // Cross-day Session Invalidation: Prevent yesterday's cashier session from carrying over to today
  useEffect(() => {
    const savedToken = localStorage.getItem('pos_token');
    const savedLoginDate = localStorage.getItem('pos_login_date');
    const todayStr = new Date().toLocaleDateString('sv-SE');

    if (savedToken) {
      if (!savedLoginDate) {
        localStorage.setItem('pos_login_date', todayStr);
      } else if (savedLoginDate !== todayStr) {
        console.warn(`[Security] Sesi kasir berasal dari tanggal kemarin (${savedLoginDate}). Memaksa login ulang untuk tanggal hari ini (${todayStr}).`);
        handleLogout();
      }
    }
  }, []);

  // Initialize and handshake device UUID
  useEffect(() => {
    let activeUuid = localStorage.getItem('pos_device_uuid');
    if (!activeUuid) {
      activeUuid = crypto.randomUUID();
      localStorage.setItem('pos_device_uuid', activeUuid);
      setDeviceUuid(activeUuid);
    }

    const performHandshake = async () => {
      if (!navigator.onLine) {
        const cachedStatus = localStorage.getItem('pos_device_status');
        if (cachedStatus === 'APPROVED') {
          setDeviceStatus('approved');
          setDeviceInfo({
            branchId: localStorage.getItem('pos_device_branch_id'),
            branchName: localStorage.getItem('pos_device_branch_name'),
            branchCode: localStorage.getItem('pos_device_branch_code'),
            branchAddress: localStorage.getItem('pos_device_branch_address') || '',
            terminalId: localStorage.getItem('pos_device_terminal_id'),
            terminalName: localStorage.getItem('pos_device_terminal_name'),
            deviceMode: localStorage.getItem('pos_device_mode') || 'AUTO'
          });
          return;
        }
      }

      const controller = new AbortController();
      const timeoutId = setTimeout(() => controller.abort(), 2000);

      try {
        const response = await fetch('/api/v1/devices/handshake', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          signal: controller.signal,
          body: JSON.stringify({
            device_uuid: activeUuid,
            name: isAndroidPosApp() ? 'Tablet Kasir Android' : ('Kasir ' + (navigator.platform || 'Desktop')),
            device_mode: isAndroidPosApp() ? 'POS_KASIR' : 'AUTO'
          })
        });
        clearTimeout(timeoutId);

        const data = await response.json();
        if (data.status === 'APPROVED') {
          setDeviceStatus('approved');
          setDeviceInfo({
            branchId: data.branch_id,
            branchName: data.branch_name,
            branchCode: data.branch_code,
            branchAddress: data.branch_address,
            terminalId: data.terminal_id,
            terminalName: data.terminal_name,
            deviceMode: data.device_mode || 'POS_KASIR'
          });
          // Cache in local storage for offline fallback
          localStorage.setItem('pos_device_status', 'APPROVED');
          localStorage.setItem('pos_device_branch_id', data.branch_id || '');
          localStorage.setItem('pos_device_branch_name', data.branch_name || '');
          localStorage.setItem('pos_device_branch_code', data.branch_code || '');
          localStorage.setItem('pos_device_branch_address', data.branch_address || '');
          localStorage.setItem('pos_device_terminal_id', data.terminal_id || '');
          localStorage.setItem('pos_device_terminal_name', data.terminal_name || '');
          localStorage.setItem('pos_device_mode', data.device_mode || 'POS_KASIR');
        } else if (data.status === 'BLOCKED') {
          setDeviceStatus('blocked');
          localStorage.setItem('pos_device_status', 'BLOCKED');
        } else {
          setDeviceStatus('pending');
          localStorage.setItem('pos_device_status', 'PENDING');
          // Retry handshake every 8 seconds if pending
          setTimeout(performHandshake, 8000);
        }
      } catch (error) {
        clearTimeout(timeoutId);
        console.warn('Handshake failed, trying offline cache fallback:', error);
        const cachedStatus = localStorage.getItem('pos_device_status');
        if (cachedStatus === 'APPROVED') {
          setDeviceStatus('approved');
          setDeviceInfo({
            branchId: localStorage.getItem('pos_device_branch_id'),
            branchName: localStorage.getItem('pos_device_branch_name'),
            branchCode: localStorage.getItem('pos_device_branch_code'),
            branchAddress: localStorage.getItem('pos_device_branch_address') || '',
            terminalId: localStorage.getItem('pos_device_terminal_id'),
            terminalName: localStorage.getItem('pos_device_terminal_name'),
            deviceMode: localStorage.getItem('pos_device_mode') || 'AUTO'
          });
        } else if (cachedStatus === 'BLOCKED') {
          setDeviceStatus('blocked');
        } else if (cachedStatus === 'PENDING') {
          setDeviceStatus('pending');
          setTimeout(performHandshake, 10000);
        } else {
          // Keep trying to connect
          setTimeout(performHandshake, 5000);
        }
      }
    };

    performHandshake();
  }, []);

  // Fetch /api/v1/user on token change to sync profile and latest permissions
  useEffect(() => {
    if (token && deviceStatus === 'approved') {
      if (!navigator.onLine) return;

      const controller = new AbortController();
      const timeoutId = setTimeout(() => controller.abort(), 2000);

      fetch('/api/v1/user', {
        headers: { 'Authorization': `Bearer ${token}` },
        signal: controller.signal
      })
        .then(res => {
          clearTimeout(timeoutId);
          if (res.status === 401) {
            handleLogout();
            throw new Error('Session expired');
          }
          return res.json();
        })
        .then(data => {
          if (data.user) {
            // Strict Branch check between logged-in user and approved device branch
            if (deviceInfo?.branchId && data.user.branch_id && data.user.branch_id !== deviceInfo.branchId) {
              const errMsg = `Akun Anda terdaftar di cabang "${data.user.branch_name || 'Cabang Lain'}", sedangkan perangkat ini dikunci untuk cabang "${deviceInfo.branchName}". Hubungi Admin!`;
              setDeviceError(errMsg);
              handleLogout();
              return;
            }
            localStorage.setItem('pos_user', JSON.stringify(data.user));
            setUser(data.user);
          }
        })
        .catch(err => {
          clearTimeout(timeoutId);
          if (err.name !== 'AbortError') {
            console.warn('Failed to refresh user profile:', err.message);
          }
        });

      return () => {
        clearTimeout(timeoutId);
        controller.abort();
      };
    }
  }, [token, deviceStatus, deviceInfo?.branchId, deviceInfo?.branchName]);

  // Device Authorization mode overrides UA detection:
  // - POS_KASIR or Android APK POS => force POS Kasir (/pos)
  // - PWA_ADMIN => force Mobile/PWA Admin (/mobile)
  // - AUTO => fallback to isMobileDevice heuristic
  const effectiveDeviceMode = isAndroidPosApp()
    ? 'POS_KASIR'
    : (deviceInfo?.deviceMode || 'AUTO');
  const shouldOpenMobilePwa =
    effectiveDeviceMode === 'PWA_ADMIN' ||
    (effectiveDeviceMode === 'AUTO' && isMobileDevice);

  const handleLoginSuccess = (newToken, userData) => {
    // Strict Branch verification before setting session
    if (deviceInfo?.branchId && userData.branch_id && userData.branch_id !== deviceInfo.branchId) {
      const errMsg = `Akun Anda terdaftar di cabang "${userData.branch_name || 'Cabang Lain'}", sedangkan perangkat ini dikunci untuk cabang "${deviceInfo.branchName}". Hubungi Admin!`;
      setDeviceError(errMsg);
      handleLogout();
      throw new Error(errMsg);
    }

    setDeviceError(null);
    const todayStr = new Date().toLocaleDateString('sv-SE');
    localStorage.setItem('pos_token', newToken);
    localStorage.setItem('pos_user', JSON.stringify(userData));
    localStorage.setItem('pos_login_date', todayStr);

    // Reset route according to authorized device_mode (POS_KASIR -> /pos, PWA_ADMIN -> /mobile)
    if (!shouldOpenMobilePwa && window.location.pathname.startsWith('/mobile')) {
      window.history.replaceState(null, '', '/pos');
    } else if (shouldOpenMobilePwa && (window.location.pathname === '/pos' || window.location.pathname === '/')) {
      window.history.replaceState(null, '', '/mobile');
    }

    setToken(newToken);
    setUser(userData);
  };

  const handleLogout = () => {
    localStorage.removeItem('pos_token');
    localStorage.removeItem('pos_user');
    localStorage.removeItem('pos_login_date');
    // Remove any obsolete legacy un-namespaced shift key
    localStorage.removeItem('pos_active_shift');
    // Note: User-specific shifts (pos_active_shift_{userId}_{terminalId}) are preserved
    // across temporary logout/rest breaks and only removed on Close Shift (EOD).
    setToken(null);
    setUser(null);
  };

  const copyToClipboard = () => {
    if (deviceUuid) {
      navigator.clipboard.writeText(deviceUuid);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    }
  };

  // 1. Device Authorization Status: Checking / Loading
  if (deviceStatus === 'checking') {
    return (
      <div className="device-auth-screen">
        <div className="device-auth-card">
          <div className="device-auth-icon-wrapper checking">
            <svg className="animate-spin" width="38" height="38" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
              <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
              <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
            </svg>
          </div>
          <h2 className="device-auth-title">Memeriksa Perangkat</h2>
          <p className="device-auth-description">Mengamankan koneksi dan memeriksa otorisasi terminal kasir Anda...</p>
        </div>
      </div>
    );
  }

  // 2. Device Authorization Status: Pending (Waiting Approval)
  if (deviceStatus === 'pending') {
    return (
      <div className="device-auth-screen">
        <div className="device-auth-card">
          <div className="device-auth-icon-wrapper pending">
            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
              <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
              <path d="M7 11V7a5 5 0 0 1 9.9-1"></path>
            </svg>
          </div>
          <h2 className="device-auth-title">Otorisasi Tertunda</h2>
          <p className="device-auth-description">
            Perangkat ini belum disetujui untuk digunakan. Silakan hubungi Administrator untuk menyetujui perangkat ini di panel Admin.
          </p>

          <div className="device-auth-uuid-container">
            <div className="device-auth-uuid-label">Device UUID Perangkat Anda</div>
            <div className="device-auth-uuid-value-row">
              <span className="device-auth-uuid-value">{deviceUuid}</span>
              <button className="device-auth-copy-btn" onClick={copyToClipboard}>
                {copied ? 'Tersalin!' : 'Salin ID'}
              </button>
            </div>
          </div>

          <div className="device-auth-status-bar">
            <div className="device-auth-pulse-dot"></div>
            <span>Menunggu persetujuan Administrator...</span>
          </div>

          <div className="device-auth-footer-brand">
            SM Inventory &copy; 2026. Powered by <a href="https://instagram.com/amn4ll" target="_blank" rel="noreferrer">Zhan_soft</a>
          </div>
        </div>
      </div>
    );
  }

  // 3. Device Authorization Status: Blocked
  if (deviceStatus === 'blocked') {
    return (
      <div className="device-auth-screen">
        <div className="device-auth-card">
          <div className="device-auth-icon-wrapper blocked">
            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
              <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
              <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
          </div>
          <h2 className="device-auth-title" style={{ color: '#ef4444' }}>Akses Diblokir</h2>
          <p className="device-auth-description">
            Perangkat kasir ini telah diblokir secara permanen oleh Administrator. Anda tidak dapat melakukan transaksi POS menggunakan perangkat ini.
          </p>

          <div className="device-auth-uuid-container" style={{ border: '1px solid rgba(239,68,68,0.2)' }}>
            <div className="device-auth-uuid-label" style={{ color: '#f87171' }}>Device UUID Diblokir</div>
            <div className="device-auth-uuid-value-row">
              <span className="device-auth-uuid-value" style={{ color: '#f87171' }}>{deviceUuid}</span>
            </div>
          </div>

          <div className="device-auth-footer-brand">
            SM Inventory &copy; 2026. Powered by <a href="https://instagram.com/zhan_soft" target="_blank" rel="noreferrer">Zhan_soft</a>
          </div>
        </div>
      </div>
    );
  }

  // 4. Device Approved -> Load normal App flow
  if (!token || !user) {
    if (shouldOpenMobilePwa) {
      return (
        <PwaAdminLogin
          onLoginSuccess={handleLoginSuccess}
          deviceInfo={deviceInfo}
          deviceError={deviceError}
        />
      );
    }

    return (
      <div className="device-auth-screen">
        <Login onLoginSuccess={handleLoginSuccess} allowMobilePwa={shouldOpenMobilePwa} />
        {deviceError && (
          <div className="device-auth-card" style={{ marginTop: '1.5rem', padding: '1.5rem', maxWidth: '400px' }}>
            <div className="device-auth-error-card">
              <strong>Gagal Login:</strong> {deviceError}
            </div>
          </div>
        )}
      </div>
    );
  }

  const isManagerOrAdmin = ['MANAGER', 'ADMIN', 'SUPERVISOR', 'SPV', 'EDP', 'SUPERADMIN', 'SUPER_ADMIN'].includes(user?.role?.toUpperCase());
  const hasEcommerceAuth = user?.custom_authorizations?.includes('PROCESS_ECOMMERCE');
  const hasSmartOrderAuth = user?.custom_authorizations?.includes('ACCESS_SMART_ORDER');
  const hasStockAuditAuth = user?.custom_authorizations?.includes('ACCESS_STOCK_AUDIT');
  const hasWarehouseCheckAuth = Boolean(user?.can_access_warehouse_check);
  const hasBIAIAuth = user?.custom_authorizations?.includes('ACCESS_BI_AI');
  const hasAuthMenu = (user?.pos_authorizations && user.pos_authorizations.length > 0) ||
    user?.custom_authorizations?.includes('APPROVE_PO') ||
    user?.custom_authorizations?.includes('APPROVE_STOCK_ADJUSTMENT');

  const canAccessDashboard = isManagerOrAdmin || hasBIAIAuth;

  return (
    <Router>
      <Suspense fallback={<PageLoader />}>
        <Routes>
          <Route path="/" element={
            shouldOpenMobilePwa ? (
              <Navigate to="/mobile" replace />
            ) : (
              user.can_access_pos ? (
                <Navigate to="/pos" replace />
              ) : canAccessDashboard ? (
                <Navigate to="/dashboard" replace />
              ) : (
                <div style={{ padding: '2rem', textAlign: 'center', marginTop: '10vh' }}>
                  <h2>Akses Ditolak</h2>
                  <p>Anda tidak memiliki izin untuk mengakses kasir (access_pos). Hubungi Admin.</p>
                  <button onClick={handleLogout} style={{ padding: '10px 20px', marginTop: '20px' }}>Logout</button>
                </div>
              )
            )
          } />

          <Route path="/pos" element={
            shouldOpenMobilePwa ? <Navigate to="/mobile" replace /> : (user.can_access_pos ? (
              <div className="app-container">
                <POSTransaction
                  branchId={deviceInfo?.branchId || user.branch_id}
                  branchName={deviceInfo?.branchName || user.branch_name}
                  branchCode={deviceInfo?.branchCode || user.branch_code}
                  branchAddress={deviceInfo?.branchAddress || user.branch_address}
                  branchPhone={deviceInfo?.branchPhone || user.branch_phone}
                  orgName={user.organization_name}
                  authToken={token}
                  user={user}
                  userName={user.name}
                  userRole={user.role}
                  onLogout={handleLogout}
                  // Locked Device Terminal Info (Props)
                  lockedTerminalId={deviceInfo?.terminalId}
                  lockedTerminalName={deviceInfo?.terminalName}
                />
              </div>
            ) : <div style={{ padding: '2rem', textAlign: 'center', marginTop: '10vh' }}><h2>Akses Ditolak</h2><p>Anda tidak memiliki izin untuk mengakses kasir (access_pos). Hubungi Admin.</p><button onClick={handleLogout} style={{ padding: '10px 20px', marginTop: '20px' }}>Logout</button></div>)
          } />

          <Route path="/dashboard" element={
            canAccessDashboard ? (
              <BIDashboard user={user} authToken={token} onBack={() => { window.location.href = shouldOpenMobilePwa ? '/mobile' : '/pos'; }} />
            ) : <Navigate to="/pos" replace />
          } />

          <Route path="/mobile" element={
            !user ? <Navigate to="/" replace /> : (!shouldOpenMobilePwa ? <Navigate to="/pos" replace /> : <MobileLayout user={user} onLogout={handleLogout} />)
          }>
            <Route index element={<Navigate to={(!canAccessDashboard) ? "scanner" : "dashboard"} replace />} />
            <Route path="dashboard" element={(!canAccessDashboard) ? <Navigate to="/mobile/scanner" replace /> : <MobileDashboard user={user} authToken={token} />} />
            <Route path="scanner" element={<MobileProductScanner user={user} authToken={token} />} />
            <Route path="auth" element={(!isManagerOrAdmin && !hasAuthMenu) ? <Navigate to="/mobile/scanner" replace /> : <MobileAuthQueue user={user} authToken={token} />} />
            <Route path="ecommerce" element={(!isManagerOrAdmin && !hasEcommerceAuth) ? <Navigate to="/mobile/scanner" replace /> : <MobileEcommerceQueue user={user} authToken={token} />} />
            <Route path="suggested-orders" element={(!isManagerOrAdmin && !hasSmartOrderAuth) ? <Navigate to="/mobile/scanner" replace /> : <MobileSuggestedOrders user={user} authToken={token} />} />
            <Route path="stock-audit" element={(!hasStockAuditAuth) ? <Navigate to="/mobile/scanner" replace /> : <MobileStockAudit user={user} authToken={token} />} />
            <Route path="warehouse-check" element={(!hasWarehouseCheckAuth) ? <Navigate to="/mobile/scanner" replace /> : <MobileWarehouseCheck user={user} authToken={token} />} />
          </Route>
        </Routes>
      </Suspense>
    </Router>
  );
}

export default App;
