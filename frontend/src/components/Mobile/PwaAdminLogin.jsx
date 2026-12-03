import React, { useState, useEffect } from 'react';
import {
  User,
  Lock,
  Eye,
  EyeOff,
  ShieldCheck,
  Store,
  ArrowRight,
  AlertCircle,
  WifiOff,
  Sparkles,
  Fingerprint,
  Delete,
  KeyRound,
  RefreshCw,
  CheckCircle2,
  Sun,
  Moon
} from 'lucide-react';

const LAST_USERNAME_KEY = 'pwa_last_username';
const QUICK_UNLOCK_KEY = 'pwa_quick_unlock_profiles';

const hashLocal = (value) => {
  const salt = 'sminventory_salt_2026';
  const str = `${value}|${salt}`;
  let hash = 0;
  for (let i = 0; i < str.length; i++) {
    const char = str.charCodeAt(i);
    hash = (hash << 5) - hash + char;
    hash = hash & hash;
  }
  return hash.toString(36);
};

const hashPasswordLocal = (uname, pwd) => hashLocal(`${uname.toLowerCase().trim()}|${pwd}`);
const hashPinLocal = (uname, pin) => hashLocal(`pin|${uname.toLowerCase().trim()}|${pin}`);

const loadQuickProfiles = () => {
  try {
    return JSON.parse(localStorage.getItem(QUICK_UNLOCK_KEY) || '{}');
  } catch {
    return {};
  }
};

const saveQuickProfiles = (profiles) => {
  try {
    localStorage.setItem(QUICK_UNLOCK_KEY, JSON.stringify(profiles));
  } catch {}
};

const bufferToBase64Url = (buffer) => {
  const bytes = new Uint8Array(buffer);
  let binary = '';
  for (let i = 0; i < bytes.byteLength; i++) {
    binary += String.fromCharCode(bytes[i]);
  }
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
};

const base64UrlToUint8Array = (base64Url) => {
  const padding = '='.repeat((4 - (base64Url.length % 4)) % 4);
  const base64 = (base64Url + padding).replace(/-/g, '+').replace(/_/g, '/');
  const raw = atob(base64);
  const arr = new Uint8Array(raw.length);
  for (let i = 0; i < raw.length; i++) {
    arr[i] = raw.charCodeAt(i);
  }
  return arr;
};

export const PwaAdminLogin = ({ onLoginSuccess, deviceInfo, deviceError }) => {
  const savedUsername = localStorage.getItem(LAST_USERNAME_KEY) || '';
  const initialProfiles = loadQuickProfiles();
  const initialProfile = savedUsername ? initialProfiles[savedUsername.toLowerCase().trim()] : null;

  // 'password' | 'quick_unlock' | 'setup_quick'
  const [authMode, setAuthMode] = useState(initialProfile ? 'quick_unlock' : 'password');
  const [activeProfile, setActiveProfile] = useState(initialProfile || null);

  // Password form state
  const [username, setUsername] = useState(savedUsername);
  const [password, setPassword] = useState('');
  const [rememberUsername, setRememberUsername] = useState(true);
  const [showPassword, setShowPassword] = useState(false);
  const [focusedField, setFocusedField] = useState(null);

  // Quick PIN & Setup state
  const [pinInput, setPinInput] = useState('');
  const [pinAttempts, setPinAttempts] = useState(0);
  const [enrollBiometricAfterPin, setEnrollBiometricAfterPin] = useState(false);
  const [setupPin, setSetupPin] = useState('');
  const [setupConfirmPin, setSetupConfirmPin] = useState('');
  const [setupStep, setSetupStep] = useState('pin'); // 'pin' | 'confirm' | 'biometric'
  const [pendingSession, setPendingSession] = useState(null);
  const [biometricAvailable, setBiometricAvailable] = useState(false);
  const [biometricBusy, setBiometricBusy] = useState(false);

  // Theme state synced with pos_theme
  const [theme, setTheme] = useState(() => localStorage.getItem('pos_theme') || 'dark');
  const isLight = theme === 'light';

  useEffect(() => {
    document.documentElement.setAttribute('data-theme', theme);
    localStorage.setItem('pos_theme', theme);
  }, [theme]);

  const toggleTheme = () => setTheme((prev) => (prev === 'dark' ? 'light' : 'dark'));

  // Common UI state
  const [error, setError] = useState(null);
  const [shakeKey, setShakeKey] = useState(0);
  const [isLoading, setIsLoading] = useState(false);

  const displayError = error || deviceError;

  const triggerError = (msg) => {
    setError(msg);
    setShakeKey((k) => k + 1);
    try {
      if (navigator.vibrate) navigator.vibrate([40, 40, 40]);
    } catch {}
  };

  // Detect WebAuthn platform biometric (Fingerprint / Face ID) support
  useEffect(() => {
    let mounted = true;
    const checkBiometric = async () => {
      try {
        if (
          window.isSecureContext &&
          window.PublicKeyCredential &&
          typeof window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable === 'function'
        ) {
          const available = await window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
          if (mounted) setBiometricAvailable(Boolean(available));
        }
      } catch {
        if (mounted) setBiometricAvailable(false);
      }
    };
    checkBiometric();
    return () => {
      mounted = false;
    };
  }, []);

  // Validate saved Sanctum token before granting quick unlock access
  const completeQuickSession = async (profile) => {
    setIsLoading(true);
    setError(null);
    try {
      if (!profile?.token || !profile?.user) {
        throw new Error('Data sesi lokal tidak ditemukan. Silakan masuk dengan password.');
      }

      if (navigator.onLine) {
        try {
          const controller = new AbortController();
          const timeoutId = setTimeout(() => controller.abort(), 3500);
          const res = await fetch('/api/v1/user', {
            headers: {
              'Accept': 'application/json',
              'Authorization': `Bearer ${profile.token}`
            },
            signal: controller.signal
          });
          clearTimeout(timeoutId);

          if (res.status === 401 || res.status === 403) {
            setAuthMode('password');
            setUsername(profile.username || savedUsername);
            triggerError('Sesi perangkat sudah kedaluwarsa. Silakan login ulang dengan password.');
            return;
          }
          if (res.ok) {
            const data = await res.json();
            const freshUser = data.user || data || profile.user;
            onLoginSuccess(profile.token, freshUser);
            return;
          }
        } catch {
          // Network timeout -> allow offline fallback
        }
      }

      onLoginSuccess(profile.token, profile.user);
    } catch (err) {
      triggerError(err.message);
    } finally {
      setIsLoading(false);
    }
  };

  // Handle 6-digit PIN tap in Quick Unlock mode
  const handlePinKey = async (digit) => {
    if (isLoading || !activeProfile) return;
    if (pinInput.length >= 6) return;
    setError(null);
    const nextPin = pinInput + digit;
    setPinInput(nextPin);

    if (nextPin.length === 6) {
      const enteredHash = hashPinLocal(activeProfile.username, nextPin);
      if (enteredHash === activeProfile.pinHash) {
        if (enrollBiometricAfterPin && biometricAvailable) {
          // Arahkan ke tombol langsung agar navigator.credentials.create dipanggil dari klik user langsung
          setPendingSession({
            username: activeProfile.username,
            token: activeProfile.token,
            user: activeProfile.user
          });
          setSetupPin(nextPin);
          setSetupStep('biometric');
          setEnrollBiometricAfterPin(false);
          setPinInput('');
          setAuthMode('setup_quick');
          return;
        }
        await completeQuickSession(activeProfile);
      } else {
        const nextAttempts = pinAttempts + 1;
        setPinAttempts(nextAttempts);
        setPinInput('');
        if (nextAttempts >= 5) {
          setAuthMode('password');
          setUsername(activeProfile.username || '');
          triggerError('Terlalu banyak percobaan PIN salah. Silakan masuk dengan password.');
        } else {
          triggerError(`PIN salah (${nextAttempts}/5). Silakan coba lagi.`);
        }
      }
    }
  };

  // Trigger WebAuthn Biometric Unlock (Fingerprint / Face ID)
  const handleBiometricUnlock = async () => {
    if (!biometricAvailable || !activeProfile?.webauthnCredentialId || biometricBusy || isLoading) return;
    setBiometricBusy(true);
    setError(null);
    try {
      const challenge = new Uint8Array(32);
      crypto.getRandomValues(challenge);
      const assertion = await navigator.credentials.get({
        publicKey: {
          challenge,
          allowCredentials: [
            {
              type: 'public-key',
              id: base64UrlToUint8Array(activeProfile.webauthnCredentialId),
              transports: ['internal']
            }
          ],
          userVerification: 'required',
          timeout: 60000
        }
      });

      if (assertion) {
        await completeQuickSession(activeProfile);
      }
    } catch (err) {
      if (err?.name !== 'NotAllowedError') {
        triggerError('Verifikasi biometrik gagal. Silakan gunakan PIN atau password.');
      }
    } finally {
      setBiometricBusy(false);
    }
  };

  // Register Biometric credential during setup
  const registerBiometricCredential = async (uname, displayName) => {
    if (!biometricAvailable) {
      return { ok: false, message: 'Perangkat atau browser ini tidak mendukung autentikasi biometrik.' };
    }
    try {
      const challenge = new Uint8Array(32);
      const userId = new TextEncoder().encode(uname.toLowerCase().trim());
      crypto.getRandomValues(challenge);

      const host = window.location.hostname;
      const isIp = /^\d+\.\d+\.\d+\.\d+$/.test(host) || host.includes(':');
      if (isIp) {
        return {
          ok: false,
          message: 'Sidik jari WebAuthn membutuhkan domain HTTPS (tidak bisa menggunakan alamat IP langsung).'
        };
      }

      const cred = await navigator.credentials.create({
        publicKey: {
          challenge,
          rp: { name: 'SM Inventory PWA', id: host },
          user: {
            id: userId,
            name: uname,
            displayName: displayName || uname
          },
          pubKeyCredParams: [
            { type: 'public-key', alg: -7 },
            { type: 'public-key', alg: -257 }
          ],
          authenticatorSelection: {
            authenticatorAttachment: 'platform',
            userVerification: 'required',
            residentKey: 'discouraged',
            requireResidentKey: false
          },
          attestation: 'none',
          timeout: 60000
        }
      });

      if (!cred) {
        return { ok: false, message: 'Pendaftaran sidik jari tidak menghasilkan kredensial.' };
      }
      return { ok: true, credentialId: bufferToBase64Url(cred.rawId) };
    } catch (e) {
      console.warn('WebAuthn registration failed:', e);
      const errName = e?.name || 'Error';
      if (errName === 'NotAllowedError') {
        return { ok: false, message: 'Sensor sidik jari dibatalkan atau belum diaktifkan di pengaturan kunci layar HP.' };
      }
      if (errName === 'SecurityError') {
        return { ok: false, message: 'Browser menolak biometrik karena koneksi bukan domain HTTPS yang valid.' };
      }
      return { ok: false, message: `Gagal mendaftarkan sidik jari (${errName}: ${e?.message || 'tidak didukung'}).` };
    }
  };

  // Handle Password Login
  const handleLogin = async (e) => {
    e.preventDefault();
    const cleanUsername = username.trim();
    if (!cleanUsername || !password) return;
    setIsLoading(true);
    setError(null);

    try {
      let isOffline = !navigator.onLine;
      let res = null;
      let data = null;

      if (!isOffline) {
        try {
          const controller = new AbortController();
          const timeoutId = setTimeout(() => controller.abort(), 4000);

          res = await fetch('/api/v1/login', {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json'
            },
            body: JSON.stringify({ username: cleanUsername, password }),
            signal: controller.signal
          });
          clearTimeout(timeoutId);

          if (!res.ok && res.status >= 500) {
            isOffline = true;
          } else {
            data = await res.json();
          }
        } catch {
          isOffline = true;
        }
      }

      let loggedToken = null;
      let loggedUser = null;

      if (isOffline) {
        const offlineUsers = JSON.parse(localStorage.getItem('pos_offline_users') || '{}');
        const cachedUser = offlineUsers[cleanUsername.toLowerCase()];

        if (cachedUser) {
          const enteredHash = hashPasswordLocal(cleanUsername, password);
          if (enteredHash === cachedUser.hash) {
            loggedToken = cachedUser.token;
            loggedUser = cachedUser.user;
          } else {
            throw new Error('Password salah (Mode Offline)');
          }
        } else {
          throw new Error('Koneksi offline. Akun ini belum pernah login di perangkat ini.');
        }
      } else {
        if (!res.ok) {
          throw new Error(data?.message || `Login gagal (HTTP ${res?.status})`);
        }
        loggedToken = data.token;
        loggedUser = data.user;

        // Cache credentials hash for offline access
        const hash = hashPasswordLocal(cleanUsername, password);
        const offlineUsers = JSON.parse(localStorage.getItem('pos_offline_users') || '{}');
        offlineUsers[cleanUsername.toLowerCase()] = {
          hash,
          token: loggedToken,
          user: loggedUser
        };
        localStorage.setItem('pos_offline_users', JSON.stringify(offlineUsers));
      }

      // Save or clear remembered username
      if (rememberUsername) {
        localStorage.setItem(LAST_USERNAME_KEY, cleanUsername);
      } else {
        localStorage.removeItem(LAST_USERNAME_KEY);
      }

      // Update token on existing Quick Unlock profile if present
      const key = cleanUsername.toLowerCase();
      const profiles = loadQuickProfiles();
      if (profiles[key]) {
        profiles[key] = {
          ...profiles[key],
          token: loggedToken,
          user: loggedUser,
          name: loggedUser?.name || cleanUsername
        };
        saveQuickProfiles(profiles);
        onLoginSuccess(loggedToken, loggedUser);
        return;
      }

      // Offer optional Quick PIN / Biometric setup if remembered & not skipped before
      const skipped = localStorage.getItem(`pwa_quick_skip_${key}`) === '1';
      if (rememberUsername && !skipped) {
        setPendingSession({ username: cleanUsername, token: loggedToken, user: loggedUser });
        setSetupPin('');
        setSetupConfirmPin('');
        setSetupStep('pin');
        setAuthMode('setup_quick');
        return;
      }

      onLoginSuccess(loggedToken, loggedUser);
    } catch (err) {
      triggerError(err.message);
    } finally {
      setIsLoading(false);
    }
  };

  // Handle PIN setup numpad
  const handleSetupPinKey = (digit) => {
    setError(null);
    if (setupStep === 'pin') {
      if (setupPin.length >= 6) return;
      const next = setupPin + digit;
      setSetupPin(next);
      if (next.length === 6) {
        setTimeout(() => setSetupStep('confirm'), 160);
      }
    } else {
      if (setupConfirmPin.length >= 6) return;
      const next = setupConfirmPin + digit;
      setSetupConfirmPin(next);
      if (next.length === 6) {
        if (next !== setupPin) {
          setSetupConfirmPin('');
          triggerError('Konfirmasi PIN tidak cocok. Silakan ulangi.');
        } else if (biometricAvailable) {
          // Lanjut ke langkah opsional aktivasi Sidik Jari / Face ID
          setSetupStep('biometric');
        } else {
          finalizeQuickSetup(next, false);
        }
      }
    }
  };

  const finalizeQuickSetup = async (pin, withBiometric) => {
    if (!pendingSession) return;
    setIsLoading(true);
    setError(null);
    try {
      let credId = null;
      if (withBiometric && biometricAvailable) {
        const bioRes = await registerBiometricCredential(pendingSession.username, pendingSession.user?.name);
        if (!bioRes.ok) {
          triggerError(bioRes.message);
          return;
        }
        credId = bioRes.credentialId;
      }
      const key = pendingSession.username.toLowerCase();
      const profiles = loadQuickProfiles();
      profiles[key] = {
        username: pendingSession.username,
        name: pendingSession.user?.name || pendingSession.username,
        role: pendingSession.user?.role || '',
        pinHash: hashPinLocal(pendingSession.username, pin),
        webauthnCredentialId: credId,
        token: pendingSession.token,
        user: pendingSession.user
      };
      saveQuickProfiles(profiles);
      setActiveProfile(profiles[key]);
      onLoginSuccess(pendingSession.token, pendingSession.user);
    } finally {
      setIsLoading(false);
    }
  };

  const handleSkipQuickSetup = () => {
    if (!pendingSession) return;
    try {
      localStorage.setItem(`pwa_quick_skip_${pendingSession.username.toLowerCase()}`, '1');
    } catch {}
    onLoginSuccess(pendingSession.token, pendingSession.user);
  };

  const handleSwitchAccount = () => {
    setError(null);
    setPinInput('');
    setPassword('');
    setUsername('');
    setActiveProfile(null);
    setAuthMode('password');
  };

  const userInitial = (activeProfile?.name || activeProfile?.username || 'A').charAt(0).toUpperCase();

  return (
    <div className={`pwa-login-root ${isLight ? 'is-light' : 'is-dark'}`}>
      <style>{`
        .pwa-login-root {
          --pl-bg: radial-gradient(circle at 18% 18%, #064e3b 0%, #0f172a 46%, #020617 100%);
          --pl-text: #f8fafc;
          --pl-muted: #94a3b8;
          --pl-card-bg: rgba(15, 23, 42, 0.74);
          --pl-card-border: rgba(255, 255, 255, 0.12);
          --pl-card-shadow: 0 25px 60px -12px rgba(0, 0, 0, 0.55), inset 0 1px 0 rgba(255, 255, 255, 0.12);
          --pl-input-bg: rgba(15, 23, 42, 0.65);
          --pl-input-focus-bg: rgba(15, 23, 42, 0.92);
          --pl-input-border: rgba(255, 255, 255, 0.12);
          --pl-placeholder: #475569;
          --pl-chip-bg: rgba(255, 255, 255, 0.06);
          --pl-chip-border: rgba(255, 255, 255, 0.1);
          --pl-chip-text: #cbd5e1;
          --pl-key-bg: rgba(255, 255, 255, 0.06);
          --pl-key-hover: rgba(255, 255, 255, 0.14);
          --pl-key-border: rgba(255, 255, 255, 0.1);
          --pl-grid: rgba(255, 255, 255, 0.03);
          --pl-divider: rgba(255, 255, 255, 0.08);
          --pl-orb-opacity: 0.38;

          position: relative;
          min-height: 100vh;
          min-height: 100dvh;
          width: 100%;
          display: flex;
          flex-direction: column;
          align-items: center;
          justify-content: center;
          padding: 1.5rem 1.25rem;
          box-sizing: border-box;
          overflow: hidden;
          background: var(--pl-bg);
          color: var(--pl-text);
          font-family: inherit;
          transition: background 0.35s ease, color 0.25s ease;
        }

        .pwa-login-root.is-light {
          --pl-bg: radial-gradient(circle at 15% 12%, #d1fae5 0%, #f0fdf4 42%, #f8fafc 100%);
          --pl-text: #0f172a;
          --pl-muted: #64748b;
          --pl-card-bg: rgba(255, 255, 255, 0.88);
          --pl-card-border: rgba(16, 185, 129, 0.18);
          --pl-card-shadow: 0 22px 50px -12px rgba(15, 23, 42, 0.12), 0 4px 16px rgba(16, 185, 129, 0.08);
          --pl-input-bg: #f8fafc;
          --pl-input-focus-bg: #ffffff;
          --pl-input-border: #cbd5e1;
          --pl-placeholder: #94a3b8;
          --pl-chip-bg: #f1f5f9;
          --pl-chip-border: #e2e8f0;
          --pl-chip-text: #334155;
          --pl-key-bg: #f8fafc;
          --pl-key-hover: #ecfdf5;
          --pl-key-border: #e2e8f0;
          --pl-grid: rgba(15, 23, 42, 0.035);
          --pl-divider: rgba(15, 23, 42, 0.08);
          --pl-orb-opacity: 0.28;
        }

        .pwa-theme-fab {
          position: fixed;
          top: 16px;
          right: 16px;
          z-index: 30;
          width: 42px;
          height: 42px;
          border-radius: 14px;
          background: var(--pl-card-bg);
          backdrop-filter: blur(14px);
          -webkit-backdrop-filter: blur(14px);
          border: 1px solid var(--pl-card-border);
          color: var(--pl-text);
          display: flex;
          align-items: center;
          justify-content: center;
          cursor: pointer;
          box-shadow: 0 6px 18px rgba(0, 0, 0, 0.12);
          transition: transform 0.2s cubic-bezier(0.34, 1.56, 0.64, 1), background 0.2s ease;
        }
        .pwa-theme-fab:hover { transform: scale(1.06) rotate(10deg); }
        .pwa-theme-fab:active { transform: scale(0.92); }

        .pwa-orb {
          position: absolute;
          border-radius: 50%;
          filter: blur(72px);
          opacity: var(--pl-orb-opacity);
          pointer-events: none;
          will-change: transform;
        }
        .pwa-orb-1 {
          width: 320px; height: 320px; top: -90px; left: -80px;
          background: linear-gradient(135deg, #10b981, #06b6d4);
          animation: pwaFloat1 11s ease-in-out infinite alternate;
        }
        .pwa-orb-2 {
          width: 280px; height: 280px; bottom: -80px; right: -70px;
          background: linear-gradient(135deg, #6366f1, #a855f7);
          animation: pwaFloat2 13s ease-in-out infinite alternate;
        }
        .pwa-orb-3 {
          width: 200px; height: 200px; top: 45%; right: 12%;
          background: linear-gradient(135deg, #f59e0b, #10b981);
          opacity: 0.2;
          animation: pwaFloat3 15s ease-in-out infinite alternate;
        }

        .pwa-grid-bg {
          position: absolute;
          inset: 0;
          background-image:
            linear-gradient(var(--pl-grid) 1px, transparent 1px),
            linear-gradient(90deg, var(--pl-grid) 1px, transparent 1px);
          background-size: 36px 36px;
          mask-image: radial-gradient(circle at center, black 30%, transparent 80%);
          pointer-events: none;
        }

        @keyframes pwaFloat1 { 0% { transform: translate(0, 0) scale(1); } 100% { transform: translate(45px, 35px) scale(1.12); } }
        @keyframes pwaFloat2 { 0% { transform: translate(0, 0) scale(1); } 100% { transform: translate(-40px, -30px) scale(1.15); } }
        @keyframes pwaFloat3 { 0% { transform: translate(0, 0) scale(0.95); } 100% { transform: translate(-30px, 40px) scale(1.1); } }
        @keyframes pwaCardEnter { 0% { opacity: 0; transform: translateY(24px) scale(0.96); } 100% { opacity: 1; transform: translateY(0) scale(1); } }
        @keyframes pwaItemRise { 0% { opacity: 0; transform: translateY(14px); } 100% { opacity: 1; transform: translateY(0); } }
        @keyframes pwaLogoFloat { 0%, 100% { transform: translateY(0px); } 50% { transform: translateY(-5px); } }
        @keyframes pwaPulseRing { 0% { transform: scale(0.95); opacity: 0.7; } 70%, 100% { transform: scale(1.22); opacity: 0; } }
        @keyframes pwaShimmer { 0% { transform: translateX(-120%) skewX(-20deg); } 100% { transform: translateX(260%) skewX(-20deg); } }
        @keyframes pwaShake { 0%, 100% { transform: translateX(0); } 20%, 60% { transform: translateX(-6px); } 40%, 80% { transform: translateX(6px); } }
        @keyframes pwaDotPulse { 0%, 100% { opacity: 1; transform: scale(1); } 50% { opacity: 0.45; transform: scale(1.35); } }
        @keyframes pwaPinPop { 0% { transform: scale(0.5); } 60% { transform: scale(1.25); } 100% { transform: scale(1); } }

        .pwa-login-card {
          position: relative;
          z-index: 10;
          width: 100%;
          max-width: 400px;
          padding: 1.85rem 1.5rem 1.65rem;
          border-radius: 28px;
          background: var(--pl-card-bg);
          backdrop-filter: blur(22px);
          -webkit-backdrop-filter: blur(22px);
          border: 1px solid var(--pl-card-border);
          box-shadow: var(--pl-card-shadow);
          animation: pwaCardEnter 0.55s cubic-bezier(0.22, 1, 0.36, 1) forwards;
          box-sizing: border-box;
          transition: background 0.3s ease, border-color 0.3s ease, box-shadow 0.3s ease;
        }

        .pwa-stagger-1 { animation: pwaItemRise 0.45s cubic-bezier(0.22, 1, 0.36, 1) 0.06s both; }
        .pwa-stagger-2 { animation: pwaItemRise 0.45s cubic-bezier(0.22, 1, 0.36, 1) 0.14s both; }
        .pwa-stagger-3 { animation: pwaItemRise 0.45s cubic-bezier(0.22, 1, 0.36, 1) 0.22s both; }
        .pwa-stagger-4 { animation: pwaItemRise 0.45s cubic-bezier(0.22, 1, 0.36, 1) 0.30s both; }

        .pwa-logo-wrap {
          position: relative; width: 68px; height: 68px; margin: 0 auto 0.9rem;
          display: flex; align-items: center; justify-content: center;
          animation: pwaLogoFloat 4s ease-in-out infinite;
        }
        .pwa-logo-ring {
          position: absolute; inset: -4px; border-radius: 22px;
          border: 2px solid rgba(16, 185, 129, 0.55);
          animation: pwaPulseRing 2.8s cubic-bezier(0.2, 0.8, 0.4, 1) infinite;
        }
        .pwa-logo-box {
          width: 68px; height: 68px; border-radius: 20px;
          background: linear-gradient(135deg, #10b981 0%, #059669 100%);
          border: 1px solid rgba(255, 255, 255, 0.25);
          display: flex; align-items: center; justify-content: center;
          overflow: hidden; box-shadow: 0 12px 28px rgba(16, 185, 129, 0.35);
        }

        .pwa-badge-row {
          display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px;
          border-radius: 9999px; background: rgba(16, 185, 129, 0.14);
          border: 1px solid rgba(16, 185, 129, 0.32); color: #10b981;
          font-size: 0.7rem; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase;
        }
        .pwa-login-root.is-light .pwa-badge-row { color: #059669; background: rgba(16, 185, 129, 0.12); }
        .pwa-live-dot {
          width: 7px; height: 7px; border-radius: 50%; background: #10b981;
          box-shadow: 0 0 8px #10b981; animation: pwaDotPulse 1.8s ease-in-out infinite;
        }
        .pwa-branch-chip {
          margin-top: 0.6rem; display: inline-flex; align-items: center; justify-content: center;
          gap: 6px; padding: 5px 12px; border-radius: 12px;
          background: var(--pl-chip-bg); border: 1px solid var(--pl-chip-border);
          color: var(--pl-chip-text); font-size: 0.76rem; font-weight: 600; max-width: 100%;
        }

        .pwa-field-label {
          display: flex; justify-content: space-between; align-items: center;
          font-size: 0.74rem; font-weight: 700; color: var(--pl-muted);
          margin-bottom: 6px; letter-spacing: 0.03em; text-transform: uppercase;
        }
        .pwa-input-wrap {
          position: relative; display: flex; align-items: center; border-radius: 14px;
          background: var(--pl-input-bg); border: 1.5px solid var(--pl-input-border);
          transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
        }
        .pwa-input-wrap.is-focused {
          border-color: #10b981; background: var(--pl-input-focus-bg);
          box-shadow: 0 0 0 4px rgba(16, 185, 129, 0.16);
        }
        .pwa-input-icon {
          position: absolute; left: 14px; color: var(--pl-muted); display: flex; align-items: center;
          transition: color 0.2s ease; pointer-events: none;
        }
        .pwa-input-wrap.is-focused .pwa-input-icon { color: #10b981; }
        .pwa-input {
          width: 100%; padding: 13px 44px 13px 42px; background: transparent;
          border: none; outline: none; color: var(--pl-text); font-size: 0.95rem; font-weight: 500; box-sizing: border-box;
        }
        .pwa-input::placeholder { color: var(--pl-placeholder); }
        .pwa-eye-btn {
          position: absolute; right: 10px; background: transparent; border: none; color: var(--pl-muted);
          cursor: pointer; padding: 6px; border-radius: 8px; display: flex; align-items: center; justify-content: center;
        }
        .pwa-eye-btn:hover { color: var(--pl-text); background: var(--pl-chip-bg); }

        .pwa-submit-btn {
          position: relative; overflow: hidden; width: 100%; margin-top: 0.35rem;
          padding: 14px 20px; border-radius: 14px; border: none;
          background: linear-gradient(135deg, #10b981 0%, #059669 100%);
          color: #ffffff; font-size: 0.95rem; font-weight: 800; cursor: pointer;
          display: flex; align-items: center; justify-content: center; gap: 8px;
          box-shadow: 0 10px 24px -4px rgba(16, 185, 129, 0.45);
          transition: transform 0.15s ease, box-shadow 0.2s ease, opacity 0.2s ease;
        }
        .pwa-submit-btn:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 14px 28px -4px rgba(16, 185, 129, 0.55); }
        .pwa-submit-btn:active:not(:disabled) { transform: scale(0.98); }
        .pwa-submit-btn:disabled { opacity: 0.65; cursor: not-allowed; }
        .pwa-btn-shimmer {
          position: absolute; top: 0; left: 0; width: 45%; height: 100%;
          background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.35), transparent);
          animation: pwaShimmer 3.2s infinite; pointer-events: none;
        }

        .pwa-error-box {
          display: flex; align-items: flex-start; gap: 8px; padding: 10px 12px;
          border-radius: 12px; background: rgba(239, 68, 68, 0.12);
          border: 1px solid rgba(239, 68, 68, 0.35); color: #ef4444;
          font-size: 0.8rem; line-height: 1.4; margin-bottom: 0.9rem;
          animation: pwaShake 0.42s ease;
        }
        .pwa-login-root.is-dark .pwa-error-box { color: #fca5a5; }

        /* Quick PIN Dots & Numpad */
        .pwa-pin-dots {
          display: flex; justify-content: center; gap: 12px; margin: 1.1rem 0 1.25rem;
        }
        .pwa-pin-dot {
          width: 14px; height: 14px; border-radius: 50%;
          border: 2px solid var(--pl-input-border);
          background: transparent;
          transition: background 0.15s ease, border-color 0.15s ease;
        }
        .pwa-pin-dot.filled {
          background: #10b981; border-color: #10b981;
          box-shadow: 0 0 12px rgba(16, 185, 129, 0.55);
          animation: pwaPinPop 0.22s ease;
        }

        .pwa-numpad {
          display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px;
          max-width: 270px; margin: 0 auto;
        }
        .pwa-num-key {
          height: 54px; border-radius: 16px; border: 1px solid var(--pl-key-border);
          background: var(--pl-key-bg); color: var(--pl-text);
          font-size: 1.3rem; font-weight: 700; cursor: pointer;
          display: flex; align-items: center; justify-content: center;
          transition: background 0.12s ease, transform 0.1s ease;
          user-select: none; -webkit-tap-highlight-color: transparent;
        }
        .pwa-num-key:hover:not(:disabled) { background: var(--pl-key-hover); }
        .pwa-num-key:active:not(:disabled) { transform: scale(0.93); background: rgba(16, 185, 129, 0.2); }
        .pwa-num-key.accent {
          background: rgba(16, 185, 129, 0.14); border-color: rgba(16, 185, 129, 0.35); color: #10b981;
        }
        .pwa-num-key.muted {
          background: transparent; border-color: transparent; color: var(--pl-muted);
        }

        .pwa-link-row {
          margin-top: 1.25rem; padding-top: 0.9rem; border-top: 1px solid var(--pl-divider);
          display: flex; justify-content: space-between; align-items: center; gap: 0.5rem;
        }
        .pwa-ghost-btn {
          background: transparent; border: none; color: var(--pl-muted); font-size: 0.78rem;
          font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 5px;
          padding: 5px 8px; border-radius: 8px; transition: color 0.15s ease, background 0.15s ease;
        }
        .pwa-ghost-btn:hover { color: var(--pl-text); background: var(--pl-chip-bg); }

        .pwa-spinner {
          width: 18px; height: 18px;
          border: 2.5px solid rgba(255, 255, 255, 0.3);
          border-top-color: #ffffff; border-radius: 50%;
          animation: spin 0.7s linear infinite;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
      `}</style>

      {/* Theme Toggle Button */}
      <button
        type="button"
        className="pwa-theme-fab"
        onClick={toggleTheme}
        title={isLight ? 'Ubah ke Mode Gelap' : 'Ubah ke Mode Terang'}
        aria-label="Toggle Theme"
      >
        {isLight ? <Moon size={19} color="#6366f1" /> : <Sun size={19} color="#f59e0b" />}
      </button>

      {/* Ambient Animated Background */}
      <div className="pwa-orb pwa-orb-1" />
      <div className="pwa-orb pwa-orb-2" />
      <div className="pwa-orb pwa-orb-3" />
      <div className="pwa-grid-bg" />

      {/* Main Glass Card */}
      <div className="pwa-login-card">
        {/* MODE 1: QUICK UNLOCK (PIN 6 DIGIT + BIOMETRIC) */}
        {authMode === 'quick_unlock' && activeProfile && (
          <div>
            <div className="pwa-stagger-1" style={{ textAlign: 'center' }}>
              <div style={{
                width: 64, height: 64, borderRadius: '20px', margin: '0 auto 0.75rem',
                background: 'linear-gradient(135deg, #f59e0b, #6366f1)',
                display: 'flex', alignItems: 'center', justifyContent: 'center',
                fontSize: '1.6rem', fontWeight: 900, color: '#fff',
                boxShadow: '0 12px 26px rgba(99, 102, 241, 0.35)'
              }}>
                {userInitial}
              </div>

              <div className="pwa-badge-row">
                <span className="pwa-live-dot" />
                <ShieldCheck size={13} />
                <span>Login Cepat PWA Admin</span>
              </div>

              <h2 style={{ margin: '0.65rem 0 0.15rem', fontSize: '1.25rem', fontWeight: 800, color: 'var(--pl-text)' }}>
                Halo, {activeProfile.name}
              </h2>
              <div style={{ fontSize: '0.78rem', color: 'var(--pl-muted)' }}>
                @{activeProfile.username} {deviceInfo?.branchName ? `• ${deviceInfo.branchName}` : ''}
              </div>
            </div>

            {displayError && (
              <div key={shakeKey} className="pwa-error-box" style={{ marginTop: '0.9rem', marginBottom: 0 }}>
                <AlertCircle size={16} style={{ flexShrink: 0, marginTop: '1px', color: '#f87171' }} />
                <span>{displayError}</span>
              </div>
            )}

            <div className="pwa-stagger-2" style={{ textAlign: 'center', marginTop: '0.65rem' }}>
              {enrollBiometricAfterPin ? (
                <div style={{
                  display: 'inline-flex', alignItems: 'center', gap: '6px',
                  padding: '6px 12px', borderRadius: '10px',
                  background: 'rgba(16, 185, 129, 0.14)', border: '1px solid rgba(16, 185, 129, 0.35)',
                  color: '#10b981', fontSize: '0.75rem', fontWeight: 700
                }}>
                  <Fingerprint size={15} />
                  <span>Masukkan PIN Anda untuk aktivasi Sidik Jari</span>
                </div>
              ) : (
                <div style={{ fontSize: '0.76rem', color: 'var(--pl-muted)', fontWeight: 600 }}>
                  {isLoading ? 'Memverifikasi sesi...' : 'Masukkan 6 digit PIN Anda'}
                </div>
              )}

              <div key={`dots-${shakeKey}`} className="pwa-pin-dots">
                {[0, 1, 2, 3, 4, 5].map((i) => (
                  <span key={i} className={`pwa-pin-dot ${i < pinInput.length ? 'filled' : ''}`} />
                ))}
              </div>
            </div>

            <div className="pwa-stagger-3 pwa-numpad">
              {['1', '2', '3', '4', '5', '6', '7', '8', '9'].map((d) => (
                <button
                  key={d}
                  type="button"
                  className="pwa-num-key"
                  disabled={isLoading}
                  onClick={() => handlePinKey(d)}
                >
                  {d}
                </button>
              ))}

              {/* Bottom Left: Biometric button if enrolled, otherwise empty */}
              {biometricAvailable && activeProfile.webauthnCredentialId ? (
                <button
                  type="button"
                  className="pwa-num-key accent"
                  disabled={isLoading || biometricBusy}
                  onClick={handleBiometricUnlock}
                  title="Buka dengan Sidik Jari / Face ID"
                >
                  <Fingerprint size={24} />
                </button>
              ) : (
                <div />
              )}

              <button
                type="button"
                className="pwa-num-key"
                disabled={isLoading}
                onClick={() => handlePinKey('0')}
              >
                0
              </button>

              <button
                type="button"
                className="pwa-num-key muted"
                disabled={isLoading || pinInput.length === 0}
                onClick={() => setPinInput((p) => p.slice(0, -1))}
                title="Hapus"
              >
                <Delete size={22} />
              </button>
            </div>

            {biometricAvailable && activeProfile.webauthnCredentialId && (
              <div style={{ textAlign: 'center', marginTop: '0.85rem' }}>
                <button
                  type="button"
                  onClick={handleBiometricUnlock}
                  disabled={isLoading || biometricBusy}
                  style={{
                    background: 'rgba(16, 185, 129, 0.14)',
                    border: '1px solid rgba(16, 185, 129, 0.35)',
                    color: '#10b981',
                    padding: '9px 16px',
                    borderRadius: '12px',
                    fontSize: '0.8rem',
                    fontWeight: 700,
                    cursor: 'pointer',
                    display: 'inline-flex',
                    alignItems: 'center',
                    gap: '6px'
                  }}
                >
                  <Fingerprint size={17} />
                  {biometricBusy ? 'Memindai Biometrik...' : 'Gunakan Sidik Jari / Face ID'}
                </button>
              </div>
            )}

            {biometricAvailable && !activeProfile.webauthnCredentialId && (
              <div style={{ textAlign: 'center', marginTop: '0.85rem' }}>
                <button
                  type="button"
                  onClick={() => {
                    setError(null);
                    setPinInput('');
                    setEnrollBiometricAfterPin((prev) => !prev);
                  }}
                  disabled={isLoading || biometricBusy}
                  style={{
                    background: enrollBiometricAfterPin ? 'rgba(239, 68, 68, 0.12)' : 'rgba(16, 185, 129, 0.14)',
                    border: `1px solid ${enrollBiometricAfterPin ? 'rgba(239, 68, 68, 0.35)' : 'rgba(16, 185, 129, 0.35)'}`,
                    color: enrollBiometricAfterPin ? '#ef4444' : '#10b981',
                    padding: '8px 14px',
                    borderRadius: '12px',
                    fontSize: '0.78rem',
                    fontWeight: 700,
                    cursor: 'pointer',
                    display: 'inline-flex',
                    alignItems: 'center',
                    gap: '6px'
                  }}
                >
                  <Fingerprint size={16} />
                  {enrollBiometricAfterPin ? 'Batal Aktivasi Sidik Jari' : 'Aktifkan Sidik Jari / Face ID'}
                </button>
              </div>
            )}

            <div className="pwa-link-row">
              <button
                type="button"
                className="pwa-ghost-btn"
                onClick={() => {
                  setError(null);
                  setPinInput('');
                  setUsername(activeProfile.username || '');
                  setAuthMode('password');
                }}
              >
                <KeyRound size={14} /> Pakai Password
              </button>
              <button type="button" className="pwa-ghost-btn" onClick={handleSwitchAccount}>
                <RefreshCw size={14} /> Ganti Akun
              </button>
            </div>
          </div>
        )}

        {/* MODE 2: OPTIONAL SETUP QUICK PIN & BIOMETRIC AFTER LOGIN */}
        {authMode === 'setup_quick' && pendingSession && (
          <div>
            {setupStep === 'biometric' ? (
              <div style={{ textAlign: 'center' }}>
                <div className="pwa-stagger-1" style={{
                  width: 72, height: 72, borderRadius: '22px', margin: '0.5rem auto 1rem',
                  background: 'rgba(16, 185, 129, 0.16)', border: '1.5px solid rgba(16, 185, 129, 0.4)',
                  color: '#10b981', display: 'flex', alignItems: 'center', justifyContent: 'center',
                  boxShadow: '0 12px 28px rgba(16, 185, 129, 0.2)'
                }}>
                  <Fingerprint size={36} />
                </div>
                <h2 className="pwa-stagger-1" style={{ margin: '0 0 0.35rem', fontSize: '1.25rem', fontWeight: 800, color: 'var(--pl-text)' }}>
                  Aktifkan Sidik Jari / Face ID?
                </h2>
                <p className="pwa-stagger-2" style={{ margin: '0 0 1.1rem', fontSize: '0.82rem', color: 'var(--pl-muted)', lineHeight: 1.45 }}>
                  PIN 6 digit siap disimpan. Ketuk tombol di bawah untuk memindai sidik jari / Face ID perangkat Anda.
                </p>

                {displayError && (
                  <div key={shakeKey} className="pwa-error-box" style={{ textAlign: 'left' }}>
                    <AlertCircle size={16} style={{ flexShrink: 0, marginTop: '1px', color: '#f87171' }} />
                    <span>{displayError}</span>
                  </div>
                )}

                <div className="pwa-stagger-3" style={{ display: 'flex', flexDirection: 'column', gap: '0.65rem' }}>
                  <button
                    type="button"
                    className="pwa-submit-btn"
                    disabled={isLoading}
                    onClick={() => finalizeQuickSetup(setupPin, true)}
                  >
                    {!isLoading && <span className="pwa-btn-shimmer" />}
                    {isLoading ? (
                      <>
                        <span className="pwa-spinner" />
                        <span>Mendaftarkan Biometrik...</span>
                      </>
                    ) : (
                      <>
                        <Fingerprint size={18} />
                        <span>Aktifkan Sidik Jari Sekarang</span>
                      </>
                    )}
                  </button>

                  <button
                    type="button"
                    className="pwa-ghost-btn"
                    disabled={isLoading}
                    onClick={() => finalizeQuickSetup(setupPin, false)}
                    style={{ justifyContent: 'center', padding: '10px' }}
                  >
                    Nanti Saja, Pakai PIN Dulu →
                  </button>
                </div>
              </div>
            ) : (
              <>
                <div className="pwa-stagger-1" style={{ textAlign: 'center', marginBottom: '0.75rem' }}>
                  <div style={{
                    width: 56, height: 56, borderRadius: '18px', margin: '0 auto 0.75rem',
                    background: 'rgba(16, 185, 129, 0.16)', border: '1px solid rgba(16, 185, 129, 0.35)',
                    color: '#10b981', display: 'flex', alignItems: 'center', justifyContent: 'center'
                  }}>
                    <CheckCircle2 size={28} />
                  </div>
                  <h2 style={{ margin: '0 0 0.25rem', fontSize: '1.2rem', fontWeight: 800, color: 'var(--pl-text)' }}>
                    Aktifkan Login Cepat?
                  </h2>
                  <p style={{ margin: 0, fontSize: '0.8rem', color: 'var(--pl-muted)', lineHeight: 1.4 }}>
                    {setupStep === 'pin'
                      ? 'Buat PIN 6 digit agar besok masuk lebih cepat tanpa ketik password.'
                      : 'Ketik ulang 6 digit PIN untuk konfirmasi.'}
                  </p>
                </div>

                {displayError && (
                  <div key={shakeKey} className="pwa-error-box">
                    <AlertCircle size={16} style={{ flexShrink: 0, marginTop: '1px', color: '#f87171' }} />
                    <span>{displayError}</span>
                  </div>
                )}

                <div className="pwa-pin-dots">
                  {[0, 1, 2, 3, 4, 5].map((i) => {
                    const len = setupStep === 'pin' ? setupPin.length : setupConfirmPin.length;
                    return <span key={i} className={`pwa-pin-dot ${i < len ? 'filled' : ''}`} />;
                  })}
                </div>

                <div className="pwa-numpad">
                  {['1', '2', '3', '4', '5', '6', '7', '8', '9'].map((d) => (
                    <button
                      key={d}
                      type="button"
                      className="pwa-num-key"
                      disabled={isLoading}
                      onClick={() => handleSetupPinKey(d)}
                    >
                      {d}
                    </button>
                  ))}
                  <div />
                  <button
                    type="button"
                    className="pwa-num-key"
                    disabled={isLoading}
                    onClick={() => handleSetupPinKey('0')}
                  >
                    0
                  </button>
                  <button
                    type="button"
                    className="pwa-num-key muted"
                    disabled={isLoading}
                    onClick={() => {
                      if (setupStep === 'pin') setSetupPin((p) => p.slice(0, -1));
                      else setSetupConfirmPin((p) => p.slice(0, -1));
                    }}
                  >
                    <Delete size={22} />
                  </button>
                </div>

                <div style={{ textAlign: 'center', marginTop: '1rem' }}>
                  <button type="button" className="pwa-ghost-btn" onClick={handleSkipQuickSetup}>
                    Lewati, langsung masuk sekarang →
                  </button>
                </div>
              </>
            )}
          </div>
        )}

        {/* MODE 3: STANDARD PASSWORD LOGIN (NO SHIFT) */}
        {authMode === 'password' && (
          <>
            <div className="pwa-stagger-1" style={{ textAlign: 'center', marginBottom: '1.35rem' }}>
              <div className="pwa-logo-wrap">
                <div className="pwa-logo-ring" />
                <div className="pwa-logo-box">
                  <img
                    src="/pwa-192x192.png"
                    alt="SM Inventory"
                    style={{ width: '54px', height: '54px', objectFit: 'contain', borderRadius: '14px' }}
                    onError={(e) => {
                      e.currentTarget.style.display = 'none';
                    }}
                  />
                </div>
              </div>

              <div className="pwa-badge-row">
                <span className="pwa-live-dot" />
                <ShieldCheck size={13} />
                <span>PWA Admin Terotorisasi</span>
              </div>

              <h1 style={{ margin: '0.7rem 0 0.2rem', fontSize: '1.42rem', fontWeight: 900, letterSpacing: '-0.02em', color: 'var(--pl-text)' }}>
                SM Inventory Mobile
              </h1>
              <p style={{ margin: 0, fontSize: '0.8rem', color: 'var(--pl-muted)', lineHeight: 1.4 }}>
                Masuk untuk manajemen stok, sidak SO, dan monitoring toko
              </p>

              {deviceInfo?.branchName && (
                <div className="pwa-branch-chip">
                  <Store size={14} color="#f59e0b" />
                  <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                    {deviceInfo.branchName}
                  </span>
                </div>
              )}

              {!navigator.onLine && (
                <div style={{ marginTop: '0.5rem', display: 'inline-flex', alignItems: 'center', gap: '5px', fontSize: '0.72rem', color: '#fbbf24', fontWeight: 600 }}>
                  <WifiOff size={13} /> Mode Offline Aktif
                </div>
              )}
            </div>

            {displayError && (
              <div key={shakeKey} className="pwa-error-box">
                <AlertCircle size={16} style={{ flexShrink: 0, marginTop: '1px', color: '#f87171' }} />
                <span>{displayError}</span>
              </div>
            )}

            <form onSubmit={handleLogin} autoComplete="off" style={{ display: 'flex', flexDirection: 'column', gap: '0.95rem' }}>
              <div className="pwa-stagger-2">
                <div className="pwa-field-label">
                  <span>Username</span>
                  {username && savedUsername && username === savedUsername && (
                    <button
                      type="button"
                      onClick={() => setUsername('')}
                      style={{ background: 'none', border: 'none', color: '#f59e0b', fontSize: '0.7rem', fontWeight: 700, cursor: 'pointer', padding: 0 }}
                    >
                      Ganti Akun
                    </button>
                  )}
                </div>
                <div className={`pwa-input-wrap ${focusedField === 'username' ? 'is-focused' : ''}`}>
                  <span className="pwa-input-icon">
                    <User size={18} />
                  </span>
                  <input
                    type="text"
                    value={username}
                    onChange={(e) => setUsername(e.target.value)}
                    onFocus={() => setFocusedField('username')}
                    onBlur={() => setFocusedField(null)}
                    required
                    className="pwa-input"
                    placeholder="Masukkan username Anda"
                    autoComplete="username"
                    autoCapitalize="none"
                    disabled={isLoading}
                  />
                </div>
              </div>

              <div className="pwa-stagger-3">
                <div className="pwa-field-label">
                  <span>Password</span>
                </div>
                <div className={`pwa-input-wrap ${focusedField === 'password' ? 'is-focused' : ''}`}>
                  <span className="pwa-input-icon">
                    <Lock size={18} />
                  </span>
                  <input
                    type={showPassword ? 'text' : 'password'}
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    onFocus={() => setFocusedField('password')}
                    onBlur={() => setFocusedField(null)}
                    required
                    className="pwa-input"
                    placeholder="••••••••"
                    autoComplete="current-password"
                    disabled={isLoading}
                  />
                  <button
                    type="button"
                    className="pwa-eye-btn"
                    onClick={() => setShowPassword((p) => !p)}
                    tabIndex={-1}
                    title={showPassword ? 'Sembunyikan password' : 'Tampilkan password'}
                  >
                    {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                  </button>
                </div>
              </div>

              {/* Remember Username Toggle */}
              <div className="pwa-stagger-3" style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                <label style={{ display: 'inline-flex', alignItems: 'center', gap: '8px', cursor: 'pointer', fontSize: '0.8rem', color: 'var(--pl-chip-text)', fontWeight: 500 }}>
                  <input
                    type="checkbox"
                    checked={rememberUsername}
                    onChange={(e) => setRememberUsername(e.target.checked)}
                    style={{ accentColor: '#10b981', width: 15, height: 15, cursor: 'pointer' }}
                  />
                  <span>Ingat username di perangkat ini</span>
                </label>
              </div>

              <div className="pwa-stagger-4">
                <button type="submit" className="pwa-submit-btn" disabled={isLoading}>
                  {!isLoading && <span className="pwa-btn-shimmer" />}
                  {isLoading ? (
                    <>
                      <span className="pwa-spinner" />
                      <span>Memverifikasi...</span>
                    </>
                  ) : (
                    <>
                      <Sparkles size={17} />
                      <span>Masuk PWA Admin</span>
                      <ArrowRight size={17} />
                    </>
                  )}
                </button>
              </div>
            </form>

            {activeProfile && (
              <div style={{ textAlign: 'center', marginTop: '0.9rem' }}>
                <button
                  type="button"
                  className="pwa-ghost-btn"
                  onClick={() => {
                    setError(null);
                    setPinInput('');
                    setAuthMode('quick_unlock');
                  }}
                >
                  <Fingerprint size={15} color="#34d399" /> Kembali ke Login Cepat ({activeProfile.name})
                </button>
              </div>
            )}
          </>
        )}
      </div>

      {/* Footer Brand */}
      <div style={{ marginTop: '1.35rem', zIndex: 10, opacity: 0.8 }}>
        <a
          href="https://www.instagram.com/amn4ll?utm_source=ig_web_button_share_sheet&igsh=ZDNlZDc0MzIxNw=="
          target="_blank"
          rel="noopener noreferrer"
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            gap: '8px',
            color: 'var(--pl-muted)',
            textDecoration: 'none',
            fontSize: '0.8rem',
            fontWeight: 500
          }}
        >
          <svg width="18" height="18" viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg" style={{ borderRadius: '5px' }}>
            <defs>
              <linearGradient id="zGradPwaLogin" x1="0%" y1="0%" x2="100%" y2="100%">
                <stop offset="0%" stopColor="#6366f1" />
                <stop offset="100%" stopColor="#f59e0b" />
              </linearGradient>
            </defs>
            <rect width="100" height="100" rx="30" fill="url(#zGradPwaLogin)" />
            <path d="M30 30H70L30 70H70" stroke="white" strokeWidth="12" strokeLinecap="round" strokeLinejoin="round" />
          </svg>
          <span>Copyright &copy; {new Date().getFullYear()} Zhan_soft</span>
        </a>
      </div>
    </div>
  );
};
