import React, {
  createContext,
  useContext,
  useState,
  useEffect,
} from 'react';

import { api, getValidToken } from '../services/api';

const AuthContext = createContext(null);

export const ALLOWED_ROLES = ['admin', 'fasil', 'penghuni'];

/**
 * Memastikan objek user memiliki struktur sesi yang sah (id & role valid).
 */
export function isValidAuthUser(candidate) {
  return Boolean(
    candidate &&
    typeof candidate === 'object' &&
    !Array.isArray(candidate) &&
    candidate.id &&
    ALLOWED_ROLES.includes(candidate.role)
  );
}

/**
 * Membaca dan memvalidasi sesi awal dari localStorage.
 * Mengembalikan null apabila token/user kosong, null, "undefined", atau rusak.
 */
function readStoredAuthUser() {
  const token = getValidToken();
  const saved = localStorage.getItem('asrama_auth_user');

  if (!token || !saved || saved === 'null' || saved === 'undefined') {
    localStorage.removeItem('asrama_auth_user');
    if (!token) localStorage.removeItem('asrama_token');
    return null;
  }

  try {
    const parsed = JSON.parse(saved);
    if (!isValidAuthUser(parsed)) {
      localStorage.removeItem('asrama_auth_user');
      localStorage.removeItem('asrama_token');
      return null;
    }
    return { ...parsed, token };
  } catch {
    localStorage.removeItem('asrama_auth_user');
    localStorage.removeItem('asrama_token');
    return null;
  }
}

export function AuthProvider({ children }) {
  const [user, setUser] = useState(() => readStoredAuthUser());

  // Loading true sampai sesi awal selesai diverifikasi.
  const [loading, setLoading] = useState(true);

  /**
   * Sinkronisasi informasi pengguna ke localStorage.
   */
  useEffect(() => {
    const token = getValidToken();
    if (isValidAuthUser(user) && token) {
      localStorage.setItem(
        'asrama_auth_user',
        JSON.stringify(user)
      );
    } else {
      localStorage.removeItem('asrama_auth_user');
      localStorage.removeItem('asrama_token');
    }
    window.dispatchEvent(new CustomEvent('asrama-auth-changed', { detail: user }));
  }, [user]);

  /**
   * Verifikasi sesi ke backend ketika aplikasi pertama kali dibuka atau akun berganti.
   */
  useEffect(() => {
    let active = true;

    const verifySession = async () => {
      const token = getValidToken();

      if (!token) {
        if (active) {
          localStorage.removeItem('asrama_auth_user');
          localStorage.removeItem('asrama_token');
          setUser(null);
          setLoading(false);
        }
        return;
      }

      try {
        const response = await api.getProfile();

        if (response?.status === 'success' && isValidAuthUser(response.data)) {
          if (active) {
            setUser((prev) => ({
              ...(prev || {}),
              ...response.data,
              kamar: response.data.nomor_kamar ?? null,
              token,
            }));
          }
        } else {
          const invalidErr = new Error('Sesi tidak valid.');
          invalidErr.status = 401;
          throw invalidErr;
        }
      } catch (err) {
        if (active) {
          const isAuthFailure = err?.status === 401 || err?.status === 403 || !isValidAuthUser(user);
          if (isAuthFailure) {
            localStorage.removeItem('asrama_token');
            localStorage.removeItem('asrama_auth_user');
            setUser(null);
          }
        }
      } finally {
        if (active) {
          setLoading(false);
        }
      }
    };

    verifySession();

    return () => {
      active = false;
    };
  }, [user?.id, user?.token]);

  /**
   * Mendengarkan pemberitahuan token tidak valid dari api.js.
   */
  useEffect(() => {
    const handleUnauthorized = () => {
      setUser(null);
      setLoading(false);
    };

    window.addEventListener(
      'asrama:unauthorized',
      handleUnauthorized
    );

    return () => {
      window.removeEventListener(
        'asrama:unauthorized',
        handleUnauthorized
      );
    };
  }, []);

  /**
   * Login ke backend.
   * Tidak mengubah global `loading` agar halaman Login tidak ter-unmount
   * oleh PublicRoute ketika kredensial salah dan pesan error tetap tampil.
   */
  const login = async (credentials) => {
    try {
      const response = await api.login(credentials);

      if (
        response &&
        response.status === 'success' &&
        isValidAuthUser(response.data) &&
        response.data.token
      ) {
        const userData = response.data;

        localStorage.setItem('asrama_token', userData.token);
        localStorage.setItem('asrama_auth_user', JSON.stringify(userData));
        setUser(userData);

        return {
          success: true,
          user: userData,
        };
      }

      throw new Error(
        response?.message || 'Login gagal.'
      );
    } catch (error) {
      return {
        success: false,
        message:
          error.message ||
          'Email/NIM atau password salah. Periksa kembali keduanya.',
      };
    }
  };

  /**
   * Logout dari backend dan frontend.
   */
  const logout = async () => {
    try {
      if (getValidToken()) {
        await api.logout();
      }
    } catch (error) {
      console.error('Logout API error:', error);
    } finally {
      localStorage.removeItem('asrama_auth_user');
      localStorage.removeItem('asrama_token');
      setUser(null);
    }
  };

  const token = getValidToken();
  const isAuthenticated = Boolean(token && isValidAuthUser(user));

  return (
    <AuthContext.Provider
      value={{
        user: isAuthenticated ? user : null,
        role: isAuthenticated ? user.role : 'guest',
        isAuthenticated,
        login,
        logout,
        loading,
        setUser,
      }}
    >
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth() {
  return useContext(AuthContext);
}
