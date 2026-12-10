import { router } from 'expo-router';
import React, { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { AppState, Platform } from 'react-native';

import {
  authApi,
  InscriptionPayload,
  notificationsApi,
  tokenStorage,
} from '@/services/api';
import { NotificationSoundService } from '@/services/notification-sound-service';

export type UserRole = 'client_proprietaire' | 'agent_immobilier';

export interface AuthUser {
  id: string;
  name: string;
  nom?: string;
  prenom?: string;
  fullName?: string;
  phone: string;
  email?: string;
  photo_profil?: string | null;
  photo_url?: string | null;
  role: UserRole;
  primary_role?: string;
  roles: string[];
  is_super_admin?: boolean;
  is_financial_owner?: boolean;
  redirect_to?: string;
  is_verifed: boolean;
  statut?: string;
  zone_id?: number | null;
  balanceFifa: number;
  created_at?: string;
}

export interface AuthResult {
  success: boolean;
  message?: string;
  code?: string;
  redirectTo?: string;
  requiresTwoFactor?: boolean;
  twoFactorToken?: string;
  destinationMasquee?: string;
  expiresIn?: number;
  testOtpCode?: string;
  role?: string;
}

export function resolveUserDashboardPath(user: AuthUser | null): string {
  if (!user) return '/login';
  const roles = user.roles || [];
  if (
    user.is_super_admin ||
    roles.includes('Super Admin Principal') ||
    roles.includes('Super Admin Technique')
  ) {
    return '/super-admin/dashboard';
  }
  if (
    roles.includes('Secrétaire') ||
    roles.includes('Responsable de zone') ||
    roles.includes('Admin')
  ) {
    return '/admin';
  }
  if (roles.includes('Agent mobilier') || user.role === 'agent_immobilier') {
    return '/agent';
  }
  return '/client';
}

interface AuthContextType {
  user: AuthUser | null;
  isAuthenticated: boolean;
  isLoading: boolean;
  unreadNotificationsCount: number;
  authModalVisible: boolean;
  authModalMode: 'login' | 'register';
  openAuthModal: (mode?: 'login' | 'register') => void;
  closeAuthModal: () => void;
  setAuthModalMode: (mode: 'login' | 'register') => void;
  login: (phone: string, password: string) => Promise<AuthResult>;
  verifyTwoFactorOtp: (twoFactorToken: string, codeOtp: string) => Promise<AuthResult>;
  resendTwoFactorOtp: (twoFactorToken: string) => Promise<AuthResult>;
  superAdminLogin: (phone: string, password: string) => Promise<AuthResult>;
  verifySuperAdminTwoFactorOtp: (twoFactorToken: string, codeOtp: string) => Promise<AuthResult>;
  resendSuperAdminTwoFactorOtp: (twoFactorToken: string) => Promise<AuthResult>;
  register: (payload: InscriptionPayload) => Promise<AuthResult>;
  logout: () => Promise<void>;
  refreshProfile: () => Promise<void>;
  refreshUnreadCount: () => Promise<void>;
  markNotificationAsRead: (id: number) => Promise<{ success: boolean; nonLues?: number }>;
  markAllNotificationsAsRead: () => Promise<{ success: boolean }>;
  hasRole: (roleName: string) => boolean;
  hasAnyRole: (roleNames: string[]) => boolean;
  getDashboardRoute: () => string;
  isAdminStaff: boolean;
  isSuperAdmin: boolean;
  isSuperAdminPrincipal: boolean;
  isFinancialOwner: boolean;
  isAgentMobilier: boolean;
  isClient: boolean;
}

const ADMIN_ROLES = [
  'Super Admin Principal',
  'Super Admin Technique',
  'Secrétaire',
  'Responsable de zone',
  'Admin',
];

const AuthContext = createContext<AuthContextType | undefined>(undefined);

function mapBackendUserToAuthUser(u: any): AuthUser {
  const roles: string[] = Array.isArray(u?.roles) ? u.roles : [];
  const role: UserRole =
    u?.role === 'agent_immobilier' || roles.includes('Agent mobilier')
      ? 'agent_immobilier'
      : 'client_proprietaire';

  return {
    id: String(u.id),
    name: u.fullName || u.name || `${u.prenom ?? ''} ${u.name ?? ''}`.trim() || 'Utilisateur',
    nom: u.nom,
    prenom: u.prenom,
    fullName: u.fullName,
    phone: u.phone || u.telephone || '',
    email: u.email,
    photo_profil: u.photo_profil ?? null,
    photo_url: u.photo_url ?? null,
    role,
    primary_role: u.primary_role,
    roles,
    is_super_admin:
      Boolean(u.is_super_admin) ||
      roles.includes('Super Admin Principal') ||
      roles.includes('Super Admin Technique'),
    is_financial_owner: Boolean(u.is_financial_owner),
    redirect_to: u.redirect_to,
    is_verifed: Boolean(u.is_verifed),
    statut: u.statut,
    zone_id: u.zone_id ?? null,
    balanceFifa: Number(u.balanceFifa ?? 0),
    created_at: u.created_at,
  };
}

export function AuthProvider({ children }: { children: React.ReactNode }) {
  const [user, setUser] = useState<AuthUser | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [unreadNotificationsCount, setUnreadNotificationsCount] = useState(0);
  const [authModalVisible, setAuthModalVisible] = useState(false);
  const [authModalMode, setAuthModalMode] = useState<'login' | 'register'>('login');

  const inFlightReadIdsRef = useRef<Set<number>>(new Set());

  useEffect(() => {
    inFlightReadIdsRef.current.clear();
    NotificationSoundService.resetSession();
  }, [user?.id]);

  const refreshUnreadCount = useCallback(async () => {
    const token = await tokenStorage.get();
    if (!token) {
      NotificationSoundService.resetSession();
      setUnreadNotificationsCount(0);
      return;
    }
    const res = await notificationsApi.list(1, 1);
    if (res.success && res.statistiques) {
      const newUnread = Number(res.statistiques.non_lues ?? 0);
      setUnreadNotificationsCount(newUnread);
      NotificationSoundService.syncUnreadCount(newUnread);
    }
  }, []);

  const markNotificationAsRead = useCallback(
    async (id: number): Promise<{ success: boolean; nonLues?: number }> => {
      if (inFlightReadIdsRef.current.has(id)) {
        return { success: false };
      }
      inFlightReadIdsRef.current.add(id);
      try {
        const res = await notificationsApi.markRead(id);
        if (res.success) {
          const nonLues = Number(res.statistiques?.non_lues ?? 0);
          setUnreadNotificationsCount(nonLues);
          NotificationSoundService.syncUnreadCount(nonLues);
          return { success: true, nonLues };
        }
        return { success: false };
      } catch {
        return { success: false };
      } finally {
        inFlightReadIdsRef.current.delete(id);
      }
    },
    []
  );

  const markAllNotificationsAsRead = useCallback(async (): Promise<{ success: boolean }> => {
    try {
      const res = await notificationsApi.markAllRead();
      if (res.success) {
        setUnreadNotificationsCount(0);
        NotificationSoundService.syncUnreadCount(0);
        return { success: true };
      }
      return { success: false };
    } catch {
      return { success: false };
    }
  }, []);

  const refreshProfile = useCallback(async () => {
    const token = await tokenStorage.get();
    if (!token) {
      setUser(null);
      setUnreadNotificationsCount(0);
      return;
    }
    const res = await authApi.profil();
    if (res.success && res.data?.user) {
      setUser(mapBackendUserToAuthUser(res.data.user));
      void refreshUnreadCount();
    } else if (res.statusCode === 401 || res.statusCode === 403) {
      await tokenStorage.remove();
      setUser(null);
      setUnreadNotificationsCount(0);
    }
  }, [refreshUnreadCount]);

  useEffect(() => {
    const restoreSession = async () => {
      try {
        const token = await tokenStorage.get();
        if (token) {
          await refreshProfile();
        }
      } catch {
        // Ignore network errors on cold start
      } finally {
        setIsLoading(false);
      }
    };
    void restoreSession();
  }, [refreshProfile]);

  // Actualisation automatique du compteur de notifications non lues (Admin secondaire, Chef de zone, Agent, Client)
  useEffect(() => {
    if (!user) return;

    const interval = setInterval(() => {
      void refreshUnreadCount();
    }, 8000);

    const onRefresh = () => {
      if (Platform.OS === 'web' && typeof document !== 'undefined' && document.hidden) {
        return;
      }
      void refreshUnreadCount();
    };

    if (Platform.OS === 'web' && typeof window !== 'undefined') {
      window.addEventListener('focus', onRefresh);
      document.addEventListener('visibilitychange', onRefresh);
    }
    const appStateSub = AppState.addEventListener('change', (state) => {
      if (state === 'active') {
        void refreshUnreadCount();
      }
    });

    return () => {
      clearInterval(interval);
      if (Platform.OS === 'web' && typeof window !== 'undefined') {
        window.removeEventListener('focus', onRefresh);
        document.removeEventListener('visibilitychange', onRefresh);
      }
      appStateSub.remove();
    };
  }, [user, refreshUnreadCount]);

  const openAuthModal = (mode: 'login' | 'register' = 'login') => {
    setAuthModalMode(mode);
    setAuthModalVisible(true);
  };

  const closeAuthModal = () => {
    setAuthModalVisible(false);
  };

  const login = async (phone: string, password: string): Promise<AuthResult> => {
    const response = await authApi.authentification({ phone, password });

    if (!response.success) {
      return {
        success: false,
        code: response.code,
        redirectTo: response.redirect_to,
        message: response.message || 'Identifiants incorrects ou erreur serveur.',
      };
    }

    // Gestion du challenge de double authentification (2FA OTP) pour les rôles administratifs classiques
    if (response.data?.requires_two_factor) {
      return {
        success: true,
        requiresTwoFactor: true,
        twoFactorToken: response.data.two_factor_token,
        destinationMasquee: response.data.destination_masquee,
        expiresIn: response.data.expires_in,
        testOtpCode: response.data.test_otp_code,
        role: response.data.role,
        message: response.message || 'Double authentification requise. Un code OTP a été envoyé.',
      };
    }

    if (!response.data?.user) {
      return {
        success: false,
        message: response.message || 'Erreur lors de la récupération du profil utilisateur.',
      };
    }

    const mappedUser = mapBackendUserToAuthUser(response.data.user);
    const redirectTo = response.data.redirect_to || resolveUserDashboardPath(mappedUser);
    setUser(mappedUser);
    setAuthModalVisible(false);
    void refreshUnreadCount();
    return {
      success: true,
      redirectTo,
      message: response.message,
    };
  };

  const verifyTwoFactorOtp = async (
    twoFactorToken: string,
    codeOtp: string
  ): Promise<AuthResult> => {
    const response = await authApi.verifierOtp2Fa({
      two_factor_token: twoFactorToken,
      code_otp: codeOtp,
    });

    if (!response.success || !response.data?.user) {
      return {
        success: false,
        code: response.code,
        redirectTo: response.redirect_to,
        message: response.message || 'Code OTP invalide ou expiré.',
      };
    }

    const mappedUser = mapBackendUserToAuthUser(response.data.user);
    const redirectTo = response.data.redirect_to || resolveUserDashboardPath(mappedUser);
    setUser(mappedUser);
    setAuthModalVisible(false);
    void refreshUnreadCount();
    return {
      success: true,
      redirectTo,
      message: response.message,
    };
  };

  const resendTwoFactorOtp = async (
    twoFactorToken: string
  ): Promise<AuthResult> => {
    const response = await authApi.renvoyerOtp2Fa({
      two_factor_token: twoFactorToken,
    });

    return {
      success: response.success,
      code: response.code,
      message: response.message,
      twoFactorToken: response.data?.two_factor_token || twoFactorToken,
      destinationMasquee: response.data?.destination_masquee,
      expiresIn: response.data?.expires_in,
      testOtpCode: response.data?.test_otp_code,
    };
  };

  const superAdminLogin = async (phone: string, password: string): Promise<AuthResult> => {
    const response = await authApi.superAdminLogin({ phone, password });

    if (!response.success) {
      return {
        success: false,
        code: response.code,
        redirectTo: response.redirect_to,
        message: response.message || 'Accès refusé ou identifiants incorrects.',
      };
    }

    if (response.data?.requires_two_factor) {
      return {
        success: true,
        requiresTwoFactor: true,
        twoFactorToken: response.data.two_factor_token,
        destinationMasquee: response.data.destination_masquee,
        expiresIn: response.data.expires_in,
        testOtpCode: response.data.test_otp_code,
        role: response.data.role,
        message: response.message || 'Double authentification Super Admin requise.',
      };
    }

    if (!response.data?.user) {
      return {
        success: false,
        message: response.message || 'Erreur lors de la récupération du profil Super Admin.',
      };
    }

    const mappedUser = mapBackendUserToAuthUser(response.data.user);
    const redirectTo = response.data.redirect_to || '/super-admin/dashboard';
    setUser(mappedUser);
    setAuthModalVisible(false);
    void refreshUnreadCount();
    return {
      success: true,
      redirectTo,
      message: response.message,
    };
  };

  const verifySuperAdminTwoFactorOtp = async (
    twoFactorToken: string,
    codeOtp: string
  ): Promise<AuthResult> => {
    const response = await authApi.superAdminVerifyOtp2Fa({
      two_factor_token: twoFactorToken,
      code_otp: codeOtp,
    });

    if (!response.success || !response.data?.user) {
      return {
        success: false,
        code: response.code,
        redirectTo: response.redirect_to,
        message: response.message || 'Code OTP invalide ou expiré.',
      };
    }

    const mappedUser = mapBackendUserToAuthUser(response.data.user);
    const redirectTo = response.data.redirect_to || '/super-admin/dashboard';
    setUser(mappedUser);
    setAuthModalVisible(false);
    void refreshUnreadCount();
    return {
      success: true,
      redirectTo,
      message: response.message,
    };
  };

  const resendSuperAdminTwoFactorOtp = async (
    twoFactorToken: string
  ): Promise<AuthResult> => {
    const response = await authApi.superAdminResendOtp2Fa({
      two_factor_token: twoFactorToken,
    });

    return {
      success: response.success,
      code: response.code,
      message: response.message,
      twoFactorToken: response.data?.two_factor_token || twoFactorToken,
      destinationMasquee: response.data?.destination_masquee,
      expiresIn: response.data?.expires_in,
      testOtpCode: response.data?.test_otp_code,
    };
  };

  const register = async (payload: InscriptionPayload): Promise<AuthResult> => {
    const response = await authApi.inscription(payload);

    if (!response.success || !response.data?.user) {
      let errorMsg = response.message || 'Erreur lors de la création du compte.';
      if (response.errors) {
        const firstFieldErrors = Object.values(response.errors)[0];
        if (firstFieldErrors && firstFieldErrors.length > 0) {
          errorMsg = firstFieldErrors[0];
        }
      }
      return {
        success: false,
        message: errorMsg,
      };
    }

    const mappedUser = mapBackendUserToAuthUser(response.data.user);
    const redirectTo = response.data.redirect_to || resolveUserDashboardPath(mappedUser);
    setUser(mappedUser);
    setAuthModalVisible(false);
    void refreshUnreadCount();
    return {
      success: true,
      redirectTo,
      message: response.message,
    };
  };

  const logout = async () => {
    const wasSuperAdmin = Boolean(
      user?.is_super_admin ||
        user?.roles?.includes('Super Admin Principal') ||
        user?.roles?.includes('Super Admin Technique')
    );

    try {
      await notificationsApi.deleteDeviceToken().catch(() => {});
      if (wasSuperAdmin) {
        await authApi.superAdminLogout();
      } else {
        await authApi.deconnexion();
      }
    } catch (e) {
      console.warn('Erreur lors de la déconnexion backend:', e);
    } finally {
      await tokenStorage.remove();
      setUser(null);
      setUnreadNotificationsCount(0);
      try {
        router.replace((wasSuperAdmin ? '/super-admin/login' : '/login') as any);
      } catch {
        // Ignore navigation error
      }
    }
  };

  const hasRole = useCallback(
    (roleName: string) => {
      return Boolean(user?.roles?.includes(roleName));
    },
    [user]
  );

  const hasAnyRole = useCallback(
    (roleNames: string[]) => {
      if (!user?.roles) return false;
      return roleNames.some((r) => user.roles.includes(r));
    },
    [user]
  );

  const getDashboardRoute = useCallback(
    () => resolveUserDashboardPath(user),
    [user]
  );

  const isSuperAdminPrincipal = hasRole('Super Admin Principal');
  const isFinancialOwner = Boolean(user?.is_financial_owner);
  const isSuperAdmin =
    Boolean(user?.is_super_admin) || isSuperAdminPrincipal || hasRole('Super Admin Technique');
  const isAdminStaff = hasAnyRole(ADMIN_ROLES);
  const isAgentMobilier = hasRole('Agent mobilier') || user?.role === 'agent_immobilier';
  const isClient = !isAdminStaff && !isAgentMobilier && (hasRole('Client') || user?.role === 'client_proprietaire');

  return (
    <AuthContext.Provider
      value={{
        user,
        isAuthenticated: Boolean(user),
        isLoading,
        unreadNotificationsCount,
        authModalVisible,
        authModalMode,
        openAuthModal,
        closeAuthModal,
        setAuthModalMode,
        login,
        verifyTwoFactorOtp,
        resendTwoFactorOtp,
        superAdminLogin,
        verifySuperAdminTwoFactorOtp,
        resendSuperAdminTwoFactorOtp,
        register,
        logout,
        refreshProfile,
        refreshUnreadCount,
        markNotificationAsRead,
        markAllNotificationsAsRead,
        hasRole,
        hasAnyRole,
        getDashboardRoute,
        isAdminStaff,
        isSuperAdmin,
        isSuperAdminPrincipal,
        isFinancialOwner,
        isAgentMobilier,
        isClient,
      }}>
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth() {
  const context = useContext(AuthContext);
  if (context === undefined) {
    throw new Error('useAuth doit être utilisé dans un AuthProvider');
  }
  return context;
}
