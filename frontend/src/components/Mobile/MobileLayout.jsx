import React, { useState, useEffect, useRef } from 'react';
import { Outlet, useNavigate, useLocation } from 'react-router-dom';
import {
  LayoutDashboard,
  QrCode,
  Sparkles,
  ShieldCheck,
  ShoppingBag,
  TrendingUp,
  ClipboardCheck,
  PackageCheck,
  RefreshCw,
  LogOut,
  Sun,
  Moon,
  Wifi
} from 'lucide-react';
import '../../index.css';

export function MobileLayout({ user, onLogout }) {
  const navigate = useNavigate();
  const location = useLocation();

  // State for theme: 'dark' or 'light'
  const [theme, setTheme] = useState(() => {
    return localStorage.getItem('pos_theme') || 'dark';
  });
  const [isOnline, setIsOnline] = useState(() => navigator.onLine);
  const [isRefreshing, setIsRefreshing] = useState(false);
  const [isDragging, setIsDragging] = useState(false);
  const [floatPos, setFloatPos] = useState(() => {
    const clamp = (x, y) => {
      const w = typeof window !== 'undefined' ? window.innerWidth : 390;
      const h = typeof window !== 'undefined' ? window.innerHeight : 800;
      return {
        x: Math.max(8, Math.min(w - 48, x)),
        y: Math.max(62, Math.min(h - 96, y)),
      };
    };
    try {
      const saved = JSON.parse(localStorage.getItem('pwa_floating_refresh_pos') || 'null');
      if (saved && typeof saved.x === 'number' && typeof saved.y === 'number') {
        return clamp(saved.x, saved.y);
      }
    } catch {}
    const w = typeof window !== 'undefined' ? window.innerWidth : 390;
    const h = typeof window !== 'undefined' ? window.innerHeight : 800;
    return clamp(w - 54, h - 148);
  });
  const dragStateRef = useRef({ active: false, startX: 0, startY: 0, origX: 0, origY: 0, moved: false });

  useEffect(() => {
    const onResize = () => {
      setFloatPos((prev) => ({
        x: Math.max(8, Math.min(window.innerWidth - 48, prev.x)),
        y: Math.max(62, Math.min(window.innerHeight - 96, prev.y)),
      }));
    };
    window.addEventListener('resize', onResize);
    return () => window.removeEventListener('resize', onResize);
  }, []);

  const handleFloatPointerDown = (e) => {
    e.currentTarget.setPointerCapture?.(e.pointerId);
    dragStateRef.current = {
      active: true,
      startX: e.clientX,
      startY: e.clientY,
      origX: floatPos.x,
      origY: floatPos.y,
      moved: false,
    };
    setIsDragging(true);
  };

  const handleFloatPointerMove = (e) => {
    const st = dragStateRef.current;
    if (!st.active) return;
    const dx = e.clientX - st.startX;
    const dy = e.clientY - st.startY;
    if (Math.hypot(dx, dy) > 6) {
      st.moved = true;
    }
    if (st.moved) {
      const next = {
        x: Math.max(8, Math.min(window.innerWidth - 48, st.origX + dx)),
        y: Math.max(62, Math.min(window.innerHeight - 96, st.origY + dy)),
      };
      setFloatPos(next);
    }
  };

  const handleFloatingRefresh = async () => {
    if (isRefreshing) return;
    setIsRefreshing(true);
    try {
      const token = localStorage.getItem('pos_token');
      if (token && navigator.onLine) {
        const res = await fetch('/api/v1/user', {
          headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
          cache: 'no-store',
        });
        if (res.ok) {
          const data = await res.json();
          if (data?.user) {
            localStorage.setItem('pos_user', JSON.stringify(data.user));
          }
        }
      }
      if ('serviceWorker' in navigator) {
        const regs = await navigator.serviceWorker.getRegistrations();
        await Promise.all(
          regs.map(async (reg) => {
            await reg.update().catch(() => {});
            reg.waiting?.postMessage({ type: 'SKIP_WAITING' });
          })
        );
      }
    } catch {}
    window.location.reload();
  };

  const handleFloatPointerUp = (e) => {
    const st = dragStateRef.current;
    if (!st.active) return;
    st.active = false;
    setIsDragging(false);
    e.currentTarget.releasePointerCapture?.(e.pointerId);
    if (st.moved) {
      try {
        localStorage.setItem('pwa_floating_refresh_pos', JSON.stringify(floatPos));
      } catch {}
    } else {
      handleFloatingRefresh();
    }
  };

  // Apply theme change dynamically
  useEffect(() => {
    document.documentElement.setAttribute('data-theme', theme);
    localStorage.setItem('pos_theme', theme);
  }, [theme]);

  useEffect(() => {
    const goOnline = () => setIsOnline(true);
    const goOffline = () => setIsOnline(false);
    window.addEventListener('online', goOnline);
    window.addEventListener('offline', goOffline);
    return () => {
      window.removeEventListener('online', goOnline);
      window.removeEventListener('offline', goOffline);
    };
  }, []);

  const toggleTheme = () => {
    setTheme(prev => (prev === 'dark' ? 'light' : 'dark'));
  };

  if (!user) {
    return null;
  }

  const isActive = (path) => location.pathname.startsWith(path);
  const isManagerOrAdmin = ['MANAGER', 'ADMIN', 'SUPERVISOR', 'SPV', 'EDP', 'SUPERADMIN', 'SUPER_ADMIN'].includes(user?.role?.toUpperCase());
  const isRestrictedRole = !isManagerOrAdmin;

  const hasEcommerceAuth = user?.custom_authorizations?.includes('PROCESS_ECOMMERCE');
  const hasSmartOrderAuth = user?.custom_authorizations?.includes('ACCESS_SMART_ORDER');
  const hasStockAuditAuth = user?.custom_authorizations?.includes('ACCESS_STOCK_AUDIT');
  const hasWarehouseCheckAuth = Boolean(user?.can_access_warehouse_check);
  const hasBIAIAuth = user?.custom_authorizations?.includes('ACCESS_BI_AI');
  const hasAuthMenu = (user?.pos_authorizations && user.pos_authorizations.length > 0) ||
    user?.custom_authorizations?.includes('APPROVE_PO') ||
    user?.custom_authorizations?.includes('APPROVE_STOCK_ADJUSTMENT');

  // Get user initials for avatar
  const userInitials = user?.name
    ? user.name.split(' ').map(n => n[0]).join('').substring(0, 2).toUpperCase()
    : 'US';

  return (
    <div className="mobile-layout">
      {/* Top Header */}
      <header className="mobile-header">
        <div className="mobile-header-left">
          <div className="mobile-brand-logo">SM</div>
          <div>
            <div className="mobile-header-title">SM Inventory PWA</div>
            <div className="mobile-header-subtitle">
              <span className={`mobile-status-dot ${isOnline ? 'online' : 'offline'}`}></span>
              {isOnline ? 'Online' : 'Offline'} &bull; {user?.name || 'Kasir'}
            </div>
          </div>
        </div>

        <div className="mobile-header-right">
          {/* Light / Dark Mode Toggle */}
          <button
            className="theme-toggle-btn"
            onClick={toggleTheme}
            title={theme === 'dark' ? "Mode Terang" : "Mode Gelap"}
            aria-label="Toggle Theme"
          >
            {theme === 'dark' ? <Sun size={19} color="#f59e0b" /> : <Moon size={19} color="#6366f1" />}
          </button>

          {/* User Avatar */}
          <div className="mobile-user-avatar" title={user.name}>
            {userInitials}
          </div>

          {/* Logout Button */}
          <button className="mobile-logout-btn" onClick={onLogout} title="Keluar">
            <LogOut size={18} />
          </button>
        </div>
      </header>

      {/* Main Content Area with Smooth Route Transition */}
      <main className="mobile-content">
        <div key={location.pathname} className="pwa-page-transition">
          <Outlet />
        </div>
      </main>

      {/* Floating Blurred Glass Bottom Dock */}
      <nav className="mobile-bottom-dock-container" aria-label="Mobile Navigation">
        {!isRestrictedRole && (
          <button
            className={`dock-item ${isActive('/mobile/dashboard') ? 'active' : ''}`}
            onClick={() => navigate('/mobile/dashboard')}
          >
            <LayoutDashboard size={22} />
            <span>Dashboard</span>
          </button>
        )}

        <button
          className={`dock-item ${isActive('/mobile/scanner') ? 'active' : ''}`}
          onClick={() => navigate('/mobile/scanner')}
        >
          <QrCode size={22} />
          <span>Cek Barang</span>
        </button>

        {hasStockAuditAuth && (
          <button
            className={`dock-item ${isActive('/mobile/stock-audit') ? 'active' : ''}`}
            onClick={() => navigate('/mobile/stock-audit')}
          >
            <ClipboardCheck size={22} color="#f59e0b" />
            <span>Sidak SO</span>
          </button>
        )}

        {hasWarehouseCheckAuth && (
          <button
            className={`dock-item ${isActive('/mobile/warehouse-check') ? 'active' : ''}`}
            onClick={() => navigate('/mobile/warehouse-check')}
          >
            <PackageCheck size={22} color="#10b981" />
            <span>Cek Gudang</span>
          </button>
        )}

        {hasSmartOrderAuth && (
          <button
            className={`dock-item ${isActive('/mobile/suggested-orders') ? 'active' : ''}`}
            onClick={() => navigate('/mobile/suggested-orders')}
          >
            <TrendingUp size={22} />
            <span>Order Pintar</span>
          </button>
        )}

        {hasAuthMenu && (
          <button
            className={`dock-item ${isActive('/mobile/auth') ? 'active' : ''}`}
            onClick={() => navigate('/mobile/auth')}
          >
            <ShieldCheck size={22} />
            <span>Otorisasi</span>
          </button>
        )}

        {hasEcommerceAuth && (
          <button
            className={`dock-item ${isActive('/mobile/ecommerce') ? 'active' : ''}`}
            onClick={() => navigate('/mobile/ecommerce')}
          >
            <ShoppingBag size={22} />
            <span>E-Commerce</span>
          </button>
        )}

        {hasBIAIAuth && (
          <button
            className="dock-item"
            onClick={() => navigate('/dashboard')}
          >
            <Sparkles size={22} color="#8b5cf6" />
            <span>AI & BI</span>
          </button>
        )}
      </nav>

      {/* Draggable Transparent Floating Refresh Button */}
      <button
        type="button"
        title="Geser untuk memindahkan, ketuk untuk refresh halaman & izin terbaru"
        aria-label="Refresh Aplikasi"
        onPointerDown={handleFloatPointerDown}
        onPointerMove={handleFloatPointerMove}
        onPointerUp={handleFloatPointerUp}
        onPointerCancel={() => {
          dragStateRef.current.active = false;
          setIsDragging(false);
        }}
        style={{
          position: 'fixed',
          left: `${floatPos.x}px`,
          top: `${floatPos.y}px`,
          width: '40px',
          height: '40px',
          borderRadius: '50%',
          border: '1px solid rgba(255, 255, 255, 0.28)',
          background: theme === 'dark' ? 'rgba(15, 23, 42, 0.72)' : 'rgba(255, 255, 255, 0.78)',
          color: theme === 'dark' ? '#e2e8f0' : '#0f172a',
          backdropFilter: 'blur(10px)',
          WebkitBackdropFilter: 'blur(10px)',
          boxShadow: '0 4px 14px rgba(0, 0, 0, 0.22)',
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'center',
          opacity: isDragging || isRefreshing ? 0.95 : 0.42,
          transition: isDragging ? 'none' : 'opacity 0.2s ease, transform 0.15s ease',
          zIndex: 1200,
          touchAction: 'none',
          userSelect: 'none',
          cursor: isDragging ? 'grabbing' : 'grab',
        }}
      >
        <RefreshCw size={18} className={isRefreshing ? 'spin' : ''} />
      </button>
    </div>
  );
}
