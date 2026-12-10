import AsyncStorage from '@react-native-async-storage/async-storage';
import Constants from 'expo-constants';
import { Platform } from 'react-native';

import type {
  AdminDemandeClientItem,
  AdminSettingsResponse,
  AdminUserItem,
  AdminVisiteItem,
  AgentDashboardData,
  AgentKycDossier,
  AgentKycItem,
  AuditLogItem,
  BackendProperty,
  CoordonneesUnmaskedData,
  DemandeDemasquageItem,
  DemandeRechercheItem,
  GrandLivreEntry,
  KkiapayWidgetConfig,
  LegalDocumentItem,
  MatchingPropertySuggestion,
  NotificationInterneItem,
  OperationalMetricsData,
  PaginatedPayload,
  PaginationMeta,
  PaymentInitData,
  PaymentOperationType,
  PaymentReceiptData,
  PropertyDocumentItem,
  PropertyInquiryItem,
  PropertyInquiryPayload,
  PublicPlatformConfig,
  RetraitItem,
  SuperAdminDashboardOverview,
  SuperAdminDashboardPeriod,
  SystemHealthReport,
  TechNotificationLogItem,
  VisiteBackendItem,
  WebhookHealthReport,
  ZonePerformanceData,
  ZoneSummary,
} from '@/types/api';

/**
 * Extrait l'adresse IP LAN de la machine de développement depuis Expo Go / Metro
 * (ex: "192.168.1.106:8081" -> "192.168.1.106") afin qu'un téléphone physique
 * Android ou iOS puisse joindre automatiquement le backend Laravel sur le port 8000.
 */
function resolveExpoLanHost(): string | null {
  if (Platform.OS === 'web') return null;

  const rawHostUri =
    Constants.expoConfig?.hostUri ||
    (Constants as any)?.manifest2?.extra?.expoGo?.debuggerHost ||
    (Constants as any)?.manifest?.debuggerHost ||
    '';

  if (typeof rawHostUri !== 'string' || !rawHostUri.trim()) {
    return null;
  }

  const withoutProtocol = rawHostUri.trim().replace(/^https?:\/\//i, '');
  const host = withoutProtocol.split('/')[0]?.split(':')[0]?.trim() || '';

  if (
    !host ||
    host === 'localhost' ||
    host === '127.0.0.1' ||
    host.endsWith('.exp.direct') ||
    host.endsWith('.expo.dev')
  ) {
    return null;
  }

  return host;
}

/**
 * URL de base de l'API backend Laravel.
 * - Configurable explicitement via EXPO_PUBLIC_API_URL
 * - Sur téléphone physique (Android / iOS via Expo Go) : IP LAN détectée automatiquement (port 8000)
 * - Sur Android Emulator : 10.0.2.2 redirige vers le localhost de la machine hôte
 * - Sur Web / iOS Simulator : 127.0.0.1:8000
 */
export const getApiBaseUrl = (): string => {
  if (process.env.EXPO_PUBLIC_API_URL) {
    return process.env.EXPO_PUBLIC_API_URL.replace(/\/+$/, '');
  }
  const lanHost = resolveExpoLanHost();
  if (lanHost) {
    return `http://${lanHost}:8000/api`;
  }
  if (Platform.OS === 'android') {
    return 'http://10.0.2.2:8000/api';
  }
  return 'http://127.0.0.1:8000/api';
};

export const getStorageBaseUrl = (): string => {
  return getApiBaseUrl().replace(/\/api$/i, '');
};

/**
 * Gestionnaire du token d'authentification Sanctum (AsyncStorage / mémoire).
 */
const AUTH_TOKEN_KEY = 'e_mobilier_auth_token';
let inMemoryToken: string | null = null;

export const tokenStorage = {
  get: async (): Promise<string | null> => {
    if (inMemoryToken) return inMemoryToken;
    try {
      const stored = await AsyncStorage.getItem(AUTH_TOKEN_KEY);
      if (stored) {
        inMemoryToken = stored;
        return stored;
      }
    } catch {
      // Ignore
    }
    if (Platform.OS === 'web' && typeof window !== 'undefined' && window?.localStorage) {
      try {
        const stored = window.localStorage.getItem(AUTH_TOKEN_KEY);
        if (stored) {
          inMemoryToken = stored;
          return stored;
        }
      } catch {
        // Ignore
      }
    }
    return inMemoryToken;
  },
  set: async (token: string): Promise<void> => {
    inMemoryToken = token;
    try {
      await AsyncStorage.setItem(AUTH_TOKEN_KEY, token);
    } catch {
      // Ignore
    }
    if (Platform.OS === 'web' && typeof window !== 'undefined' && window?.localStorage) {
      try {
        window.localStorage.setItem(AUTH_TOKEN_KEY, token);
      } catch {
        // Ignore
      }
    }
  },
  remove: async (): Promise<void> => {
    inMemoryToken = null;
    try {
      await AsyncStorage.removeItem(AUTH_TOKEN_KEY);
    } catch {
      // Ignore
    }
    if (Platform.OS === 'web' && typeof window !== 'undefined' && window?.localStorage) {
      try {
        window.localStorage.removeItem(AUTH_TOKEN_KEY);
      } catch {
        // Ignore
      }
    }
  },
};

export interface ApiResponse<T = any> {
  success: boolean;
  message?: string;
  data?: T;
  errors?: Record<string, string[]>;
  statusCode?: number;
  code?: string;
  pagination?: PaginationMeta;
  statistiques?: Record<string, any>;
  kkiapay?: KkiapayWidgetConfig;
  already_unlocked?: boolean;
  demasquage_requis?: boolean;
  [key: string]: any;
}

export interface InscriptionPayload {
  fullName: string;
  phone: string;
  email?: string;
  password: string;
  role: 'client_proprietaire' | 'agent_immobilier';
  acceptedTerms?: boolean;
}

export interface AuthentificationPayload {
  phone: string;
  password: string;
}

export interface AuthResponseData {
  user?: {
    id: string;
    name: string;
    nom?: string;
    prenom?: string;
    fullName?: string;
    phone: string;
    telephone?: string;
    email?: string;
    photo_profil?: string | null;
    photo_url?: string | null;
    role: 'client_proprietaire' | 'agent_immobilier';
    primary_role?: string;
    roles?: string[];
    is_super_admin?: boolean;
    is_financial_owner?: boolean;
    redirect_to?: string;
    is_verifed: boolean;
    statut?: string;
    zone_id?: number | null;
    balanceFifa: number;
    created_at?: string;
  };
  token?: string;
  token_type?: string;
  portal?: 'regular' | 'super_admin';
  redirect_to?: string;
  requires_two_factor?: boolean;
  two_factor_token?: string;
  destination_masquee?: string;
  expires_in?: number;
  test_otp_code?: string;
  role?: string;
}

export interface VerifierOtp2FaPayload {
  two_factor_token: string;
  code_otp: string;
}

export interface RenvoyerOtp2FaPayload {
  two_factor_token: string;
}

function buildQuery(params: Record<string, string | number | boolean | undefined | null>): string {
  const qs = new URLSearchParams();
  Object.entries(params).forEach(([key, val]) => {
    if (val !== undefined && val !== null && val !== '' && val !== 'tous') {
      qs.append(key, String(val));
    }
  });
  const str = qs.toString();
  return str ? `?${str}` : '';
}

const DEFAULT_SERVICE_UNAVAILABLE_MSG =
  'Le service est momentanément indisponible. Veuillez réessayer dans quelques instants.';
const DEFAULT_GENERIC_ERROR_MSG =
  'Une erreur est survenue. Veuillez réessayer dans quelques instants.';

const TECHNICAL_ERROR_PATTERNS: RegExp[] = [
  /SQLSTATE/i,
  /PDOException/i,
  /QueryException/i,
  /Connection refused/i,
  /\(Connection:\s*\w+/i,
  /\bHost:\s*[\w.:-]+/i,
  /\bPort:\s*\d+/i,
  /\bDatabase:\s*[\w-]+/i,
  /\bSQL:\s*(select|insert|update|delete|create|alter|drop)\b/i,
  /\bselect\s+.+\s+from\s+[`"\w]/i,
  /\binsert\s+into\s+[`"\w]/i,
  /\bupdate\s+[`"\w]+\s+set\b/i,
  /\bdelete\s+from\s+[`"\w]/i,
  /Unknown database/i,
  /Access denied for user/i,
  /server has gone away/i,
  /Base table or view not found/i,
  /Integrity constraint violation/i,
  /Syntax error or access violation/i,
  /Unknown column/i,
  /Illuminate\\/i,
  /App\\(Models|Http|Services)\\/i,
  /vendor\/laravel/i,
  /(\/opt\/|\/var\/|\/home\/|\/usr\/|C:\\\\).*\.php/i,
  /Stack trace:/i,
  /\b(Fatal|Parse) error\b/i,
  /Call to (undefined|a member function)/i,
  /Attempt to read property/i,
  /Undefined (array key|variable|property)/i,
  /No query results for model/i,
  /Target class \[.+\] does not exist/i,
  /BindingResolutionException/i,
  /MethodNotAllowedHttpException/i,
  /ECONNREFUSED|ETIMEDOUT|ENOTFOUND/i,
  /<!DOCTYPE|<html/i,
  /\b(SyntaxError|TypeError|ReferenceError)\b/,
];

export function isTechnicalErrorMessage(message: string): boolean {
  return TECHNICAL_ERROR_PATTERNS.some((pattern) => pattern.test(message));
}

export function sanitizeApiErrorMessage(
  rawMessage: unknown,
  statusCode?: number,
  fallback?: string
): string {
  const defaultMsg =
    fallback ||
    (statusCode === 503 || statusCode === 502 || statusCode === 504
      ? DEFAULT_SERVICE_UNAVAILABLE_MSG
      : DEFAULT_GENERIC_ERROR_MSG);

  if (typeof rawMessage !== 'string') {
    return defaultMsg;
  }

  const trimmed = rawMessage.trim();
  if (!trimmed) {
    return defaultMsg;
  }

  if (isTechnicalErrorMessage(trimmed)) {
    return statusCode === 503 || /connection refused|gone away|econnrefused/i.test(trimmed)
      ? DEFAULT_SERVICE_UNAVAILABLE_MSG
      : defaultMsg;
  }

  if (statusCode && statusCode >= 500 && trimmed.length > 220) {
    return defaultMsg;
  }

  return trimmed;
}

function sanitizeValidationErrors(
  rawErrors: unknown
): Record<string, string[]> | undefined {
  if (!rawErrors || typeof rawErrors !== 'object') {
    return undefined;
  }

  const sanitized: Record<string, string[]> = {};
  for (const [field, messages] of Object.entries(rawErrors as Record<string, unknown>)) {
    if (Array.isArray(messages)) {
      sanitized[field] = messages.map((msg) =>
        sanitizeApiErrorMessage(msg, 422, 'Valeur invalide.')
      );
    } else if (typeof messages === 'string') {
      sanitized[field] = [sanitizeApiErrorMessage(messages, 422, 'Valeur invalide.')];
    }
  }
  return sanitized;
}

/**
 * Fonction générique pour effectuer des requêtes vers l'API.
 * Supporte JSON et FormData (multipart/form-data).
 */
export async function apiRequest<T = any>(
  endpoint: string,
  options: RequestInit = {}
): Promise<ApiResponse<T>> {
  const baseUrl = getApiBaseUrl();
  const cleanEndpoint = endpoint.startsWith('/') ? endpoint : `/${endpoint}`;
  const url = `${baseUrl}${cleanEndpoint}`;
  const token = await tokenStorage.get();

  const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData;

  const headers: Record<string, string> = {
    Accept: 'application/json',
    ...(!isFormData ? { 'Content-Type': 'application/json' } : {}),
    ...((options.headers as Record<string, string>) || {}),
  };

  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }

  try {
    const response = await fetch(url, {
      ...options,
      headers,
    });

    const json = await response.json().catch(() => null);

    if (!response.ok) {
      const safeRest: Record<string, any> = {};
      if (json && typeof json === 'object') {
        for (const [key, value] of Object.entries(json)) {
          if (['exception', 'file', 'line', 'trace', 'error'].includes(key)) {
            continue;
          }
          safeRest[key] = value;
        }
      }

      return {
        ...safeRest,
        success: false,
        statusCode: response.status,
        message: sanitizeApiErrorMessage(json?.message, response.status),
        errors: sanitizeValidationErrors(json?.errors),
        data: json?.data,
      };
    }

    return json ? { ...json, statusCode: response.status } : { success: true, statusCode: response.status };
  } catch {
    return {
      success: false,
      message: DEFAULT_SERVICE_UNAVAILABLE_MSG,
    };
  }
}

/**
 * Méthodes d'authentification et de profil.
 */
export const authApi = {
  inscription: async (payload: InscriptionPayload): Promise<ApiResponse<AuthResponseData>> => {
    const res = await apiRequest<AuthResponseData>('/inscription', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    if (res.success && res.data?.token) {
      await tokenStorage.set(res.data.token);
    }
    return res;
  },

  authentification: async (
    payload: AuthentificationPayload
  ): Promise<ApiResponse<AuthResponseData>> => {
    const res = await apiRequest<AuthResponseData>('/login', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    if (res.success && res.data?.token) {
      await tokenStorage.set(res.data.token);
    }
    return res;
  },

  verifierOtp2Fa: async (
    payload: VerifierOtp2FaPayload
  ): Promise<ApiResponse<AuthResponseData>> => {
    const res = await apiRequest<AuthResponseData>('/login/verifier-otp', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    if (res.success && res.data?.token) {
      await tokenStorage.set(res.data.token);
    }
    return res;
  },

  renvoyerOtp2Fa: async (
    payload: RenvoyerOtp2FaPayload
  ): Promise<ApiResponse<AuthResponseData>> => {
    return apiRequest<AuthResponseData>('/login/renvoyer-otp', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },

  superAdminLogin: async (
    payload: AuthentificationPayload
  ): Promise<ApiResponse<AuthResponseData>> => {
    const res = await apiRequest<AuthResponseData>('/super-admin/login', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    if (res.success && res.data?.token) {
      await tokenStorage.set(res.data.token);
    }
    return res;
  },

  superAdminVerifyOtp2Fa: async (
    payload: VerifierOtp2FaPayload
  ): Promise<ApiResponse<AuthResponseData>> => {
    const res = await apiRequest<AuthResponseData>('/super-admin/login/verifier-otp', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    if (res.success && res.data?.token) {
      await tokenStorage.set(res.data.token);
    }
    return res;
  },

  superAdminResendOtp2Fa: async (
    payload: RenvoyerOtp2FaPayload
  ): Promise<ApiResponse<AuthResponseData>> => {
    return apiRequest<AuthResponseData>('/super-admin/login/renvoyer-otp', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },

  superAdminLogout: async (): Promise<ApiResponse> => {
    try {
      const res = await apiRequest('/super-admin/logout', { method: 'POST' });
      return res;
    } catch {
      return { success: true, message: 'Déconnecté avec succès.' };
    } finally {
      await tokenStorage.remove();
    }
  },

  superAdminDashboard: async (): Promise<ApiResponse<any>> => {
    return apiRequest('/super-admin/dashboard', { method: 'GET' });
  },

  profil: async (): Promise<ApiResponse<{ user: AuthResponseData['user'] }>> => {
    return apiRequest('/profil', { method: 'GET' });
  },

  updateProfil: async (payload: {
    name?: string;
    prenom?: string;
    email?: string | null;
    telephone?: string;
  }): Promise<ApiResponse<{ user: AuthResponseData['user'] }>> => {
    return apiRequest('/profil', {
      method: 'PUT',
      body: JSON.stringify(payload),
    });
  },

  uploadPhotoProfil: async (formData: FormData): Promise<ApiResponse<{ user: AuthResponseData['user'] }>> => {
    return apiRequest('/profil/photo', {
      method: 'POST',
      body: formData,
    });
  },

  deletePhotoProfil: async (): Promise<ApiResponse<{ user: AuthResponseData['user'] }>> => {
    return apiRequest('/profil/photo', { method: 'DELETE' });
  },

  deconnexion: async (): Promise<ApiResponse> => {
    try {
      const res = await apiRequest('/deconnexion', { method: 'POST' });
      return res;
    } catch {
      return { success: true, message: 'Déconnecté avec succès.' };
    } finally {
      await tokenStorage.remove();
    }
  },
};

/**
 * Configuration publique dynamique de la plateforme (tarifs, contacts, identité).
 */
export const publicConfigApi = {
  getConfig: async (): Promise<ApiResponse<PublicPlatformConfig>> => {
    return apiRequest('/public/config', { method: 'GET' });
  },
};

/**
 * Conformité légale : CGU & Charte de Non-Contournement.
 */
export const cguApi = {
  getCguCourante: async (): Promise<ApiResponse<LegalDocumentItem>> => {
    return apiRequest('/cgu/courante', { method: 'GET' });
  },

  signerCharte: async (acceptation = true): Promise<ApiResponse<any>> => {
    return apiRequest('/admin/charte/signer', {
      method: 'POST',
      body: JSON.stringify({ acceptation }),
    });
  },

  publierDocument: async (payload: {
    type: 'cgu' | 'charte_non_contournement';
    titre: string;
    version: string;
    contenu: string;
  }): Promise<ApiResponse<LegalDocumentItem>> => {
    return apiRequest('/admin/cgu', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },
};

/**
 * Paiements Kkiapay & Quittances officielles.
 */
export const paiementsApi = {
  getKkiapayConfig: async (): Promise<
    ApiResponse<{
      widget: KkiapayWidgetConfig;
      pricing: {
        post_client: number;
        post_agent: number;
        unlock_details: number;
        visit_fee?: number;
        current_user_post_fee: number;
      };
      user?: { name: string; phone?: string; email?: string } | null;
    }>
  > => {
    return apiRequest('/kkiapay/config', { method: 'GET' });
  },

  initier: async (payload: {
    type_operation: PaymentOperationType;
    entity_id?: number | null;
    cgu_acceptees: boolean;
  }): Promise<ApiResponse<PaymentInitData>> => {
    return apiRequest('/paiements/initier', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },

  verifier: async (payload: {
    transactionId: string;
    reference?: string;
  }): Promise<ApiResponse<any>> => {
    return apiRequest('/paiements/verifier', {
      method: 'POST',
      body: JSON.stringify({
        transactionId: payload.transactionId,
        reference: payload.reference,
      }),
    });
  },

  getStatut: async (ref: string): Promise<ApiResponse<import('@/types/api').PaymentStatusItem>> => {
    return apiRequest(`/paiements/${encodeURIComponent(ref)}/statut`, { method: 'GET' });
  },

  annuler: async (ref: string, reason?: string): Promise<ApiResponse<import('@/types/api').PaymentStatusItem>> => {
    return apiRequest(`/paiements/${encodeURIComponent(ref)}/annuler`, {
      method: 'POST',
      body: JSON.stringify(reason ? { reason } : {}),
    });
  },

  getMyPayments: async (filters?: {
    status?: string;
    payment_type?: string;
    page?: number;
    per_page?: number;
  }): Promise<ApiResponse<PaginatedPayload<import('@/types/api').PaymentStatusItem>>> => {
    const query = buildQuery(filters || {});
    return apiRequest(`/mes-paiements${query}`, { method: 'GET' });
  },

  getRecu: async (ref: string): Promise<ApiResponse<PaymentReceiptData>> => {
    return apiRequest(`/paiements/${encodeURIComponent(ref)}/recu`, { method: 'GET' });
  },
};

/**
 * Propriétés & Catalogue immobilier.
 */
export const proprietesApi = {
  getFeed: async (filters?: {
    type?: string;
    transaction_type?: string;
    commune?: string;
    arrondissement?: string;
    quartier?: string;
    prix_min?: number;
    prix_max?: number;
    surface_min?: number;
    nombres_chambres?: number;
    is_negotiable?: boolean;
    eau_courant?: string;
    accessibilite?: string;
    rental_period?: string;
    parcelle_usage?: string;
    sort?: 'recent' | 'prix_asc' | 'prix_desc' | 'surface_desc';
    search?: string;
    page?: number;
    per_page?: number;
  }): Promise<ApiResponse<PaginatedPayload<BackendProperty>>> => {
    const query = buildQuery(filters || {});
    return apiRequest(`/proprietes${query}`, { method: 'GET' });
  },

  getMyProperties: async (
    page = 1,
    filters?: { status?: string; transaction_type?: string; search?: string; per_page?: number }
  ): Promise<ApiResponse<PaginatedPayload<BackendProperty>>> => {
    const query = buildQuery({
      page,
      status: filters?.status,
      transaction_type: filters?.transaction_type,
      search: filters?.search,
      per_page: filters?.per_page,
    });
    return apiRequest(`/mes-proprietes${query}`, { method: 'GET' });
  },

  getById: async (id: number | string): Promise<ApiResponse<BackendProperty>> => {
    return apiRequest(`/proprietes/${id}`, { method: 'GET' });
  },

  create: async (formData: FormData): Promise<ApiResponse<any>> => {
    return apiRequest('/proprietes', {
      method: 'POST',
      body: formData,
    });
  },

  update: async (id: number | string, payload: FormData | Record<string, any>): Promise<ApiResponse<any>> => {
    if (typeof FormData !== 'undefined' && payload instanceof FormData) {
      return apiRequest(`/proprietes/${id}`, {
        method: 'POST',
        body: payload,
      });
    }
    return apiRequest(`/proprietes/${id}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    });
  },

  delete: async (id: number | string): Promise<ApiResponse<any>> => {
    return apiRequest(`/proprietes/${id}`, { method: 'DELETE' });
  },

  resubmit: async (id: number | string): Promise<ApiResponse<BackendProperty>> => {
    return apiRequest(`/proprietes/${id}/resoumettre`, { method: 'POST' });
  },

  getModerationHistory: async (
    id: number | string
  ): Promise<
    ApiResponse<{
      propriete: {
        id: number;
        type: string;
        transaction_type: string;
        commune: string;
        quartier?: string | null;
        prix: number | string;
        status: string;
        motif_rejet?: string | null;
        rejected_at?: string | null;
        rejected_by?: { id: number; nom_complet: string } | null;
        resubmitted_at?: string | null;
        cover_media?: import('@/types/api').PropertyMediaItem | null;
      };
      histories: import('@/types/api').PropertyModerationHistoryItem[];
    }>
  > => {
    return apiRequest(`/proprietes/${id}/moderation-historique`, { method: 'GET' });
  },

  unlockDetails: async (
    id: number | string,
    transactionId: string,
    paymentReference?: string
  ): Promise<ApiResponse<BackendProperty>> => {
    return apiRequest(`/proprietes/${id}/debloquer`, {
      method: 'POST',
      body: JSON.stringify({
        kkiapay_transaction_id: transactionId,
        ...(paymentReference ? { payment_reference: paymentReference } : {}),
      }),
    });
  },
};

/**
 * Gestion documentaire sécurisée des biens / parcelles (consultation, téléchargement, ajout, remplacement, suppression).
 */
export const propertyDocumentsApi = {
  list: async (
    propertyId: number | string
  ): Promise<
    ApiResponse<{
      property_id: number;
      document_types: Record<string, string>;
      documents: import('@/types/api').PropertyDocumentItem[];
    }>
  > => {
    return apiRequest(`/proprietes/${propertyId}/documents`, { method: 'GET' });
  },

  upload: async (
    propertyId: number | string,
    formData: FormData
  ): Promise<
    ApiResponse<{
      added: import('@/types/api').PropertyDocumentItem[];
      documents: import('@/types/api').PropertyDocumentItem[];
    }>
  > => {
    return apiRequest(`/proprietes/${propertyId}/documents`, {
      method: 'POST',
      body: formData,
    });
  },

  replace: async (
    propertyId: number | string,
    documentId: number | string,
    formData: FormData
  ): Promise<
    ApiResponse<{
      document: import('@/types/api').PropertyDocumentItem;
      documents: import('@/types/api').PropertyDocumentItem[];
    }>
  > => {
    return apiRequest(`/proprietes/${propertyId}/documents/${documentId}`, {
      method: 'POST',
      body: formData,
    });
  },

  remove: async (
    propertyId: number | string,
    documentId: number | string
  ): Promise<ApiResponse<{ documents: import('@/types/api').PropertyDocumentItem[] }>> => {
    return apiRequest(`/proprietes/${propertyId}/documents/${documentId}`, {
      method: 'DELETE',
    });
  },

  getSignedUrl: async (
    propertyId: number | string,
    documentId: number | string,
    inline = false
  ): Promise<
    ApiResponse<{
      url: string;
      expires_at: string;
      document_id: number;
      original_name?: string | null;
    }>
  > => {
    return apiRequest(`/proprietes/${propertyId}/documents/${documentId}/signed-url`, {
      method: 'POST',
      body: JSON.stringify({ inline }),
    });
  },

  getDownloadEndpointUrl: (
    propertyId: number | string,
    documentId: number | string,
    inline = false
  ): string => {
    const baseUrl = getApiBaseUrl();
    return `${baseUrl}/proprietes/${propertyId}/documents/${documentId}/download${inline ? '?inline=1' : ''}`;
  },

  openSecureDocument: async (
    propertyId: number | string,
    documentId: number | string,
    options?: { inline?: boolean; fileName?: string }
  ): Promise<{ success: boolean; message?: string }> => {
    const inline = Boolean(options?.inline);
    const url = propertyDocumentsApi.getDownloadEndpointUrl(propertyId, documentId, inline);
    const token = await tokenStorage.get();

    if (Platform.OS === 'web' && typeof window !== 'undefined') {
      try {
        const res = await fetch(url, {
          method: 'GET',
          headers: token ? { Authorization: `Bearer ${token}` } : {},
        });
        if (!res.ok) {
          const errJson = await res.json().catch(() => null);
          return {
            success: false,
            message: errJson?.message || `Impossible d'ouvrir le document (${res.status}).`,
          };
        }
        const blob = await res.blob();
        const objectUrl = window.URL.createObjectURL(blob);
        if (inline) {
          window.open(objectUrl, '_blank', 'noopener,noreferrer');
        } else {
          const a = document.createElement('a');
          a.href = objectUrl;
          a.download = options?.fileName || `document_${documentId}`;
          document.body.appendChild(a);
          a.click();
          document.body.removeChild(a);
        }
        setTimeout(() => window.URL.revokeObjectURL(objectUrl), 60000);
        return { success: true };
      } catch {
        return { success: false, message: 'Erreur réseau lors du téléchargement du document.' };
      }
    }

    // Sur mobile natif (iOS/Android) : générer une URL signée temporaire (TTL 2 min)
    // pour ouvrir/télécharger le fichier privé sans exposer de token d'authentification dans l'URL
    try {
      const signedRes = await propertyDocumentsApi.getSignedUrl(propertyId, documentId, inline);
      if (!signedRes.success || !signedRes.data?.url) {
        return {
          success: false,
          message: signedRes.message || "Impossible d'obtenir un lien de téléchargement sécurisé.",
        };
      }
      const WebBrowser = await import('expo-web-browser');
      await WebBrowser.openBrowserAsync(signedRes.data.url);
      return { success: true };
    } catch {
      return { success: false, message: "Impossible d'ouvrir le document sur cet appareil." };
    }
  },
};

/**
 * Demandes de recherche de biens (Client).
 */
export const demandesRechercheApi = {
  getMyRequests: async (filters?: {
    status?: string;
    property_type?: string;
    transaction_type?: string;
    search?: string;
    page?: number;
    per_page?: number;
  }): Promise<ApiResponse<PaginatedPayload<DemandeRechercheItem>>> => {
    const query = buildQuery(filters || {});
    return apiRequest(`/mes-demandes-recherche${query}`, { method: 'GET' });
  },

  create: async (payload: {
    property_type: 'parcelle' | 'maison' | 'chambre';
    transaction_type: 'location' | 'vente';
    target_commune: string;
    target_arrondissement?: string | null;
    target_quartier?: string | null;
    budget_max: number;
    criteria_details?: string | null;
  }): Promise<ApiResponse<DemandeRechercheItem>> => {
    return apiRequest('/demandes-recherche', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },

  getById: async (id: number | string): Promise<ApiResponse<DemandeRechercheItem>> => {
    return apiRequest(`/demandes-recherche/${id}`, { method: 'GET' });
  },

  update: async (
    id: number | string,
    payload: Partial<{
      property_type: 'parcelle' | 'maison' | 'chambre';
      transaction_type: 'location' | 'vente';
      target_commune: string;
      target_arrondissement: string | null;
      target_quartier: string | null;
      budget_max: number;
      criteria_details: string | null;
    }>
  ): Promise<ApiResponse<DemandeRechercheItem>> => {
    return apiRequest(`/demandes-recherche/${id}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    });
  },

  delete: async (id: number | string): Promise<ApiResponse<any>> => {
    return apiRequest(`/demandes-recherche/${id}`, { method: 'DELETE' });
  },
};

/**
 * Demandes de visites physiques (500 FCFA).
 */
export const visitesApi = {
  requestVisit: async (payload: {
    property_id: number | string;
    scheduled_date: string;
    kkiapay_transaction_id?: string;
    payment_reference?: string;
  }): Promise<ApiResponse<{ visite: VisiteBackendItem; paiement: any }>> => {
    return apiRequest('/visites', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },

  getMyVisits: async (status?: string, page = 1): Promise<ApiResponse<PaginatedPayload<VisiteBackendItem>>> => {
    const query = buildQuery({ status, page });
    return apiRequest(`/mes-visites${query}`, { method: 'GET' });
  },

  getById: async (id: number | string): Promise<ApiResponse<VisiteBackendItem>> => {
    return apiRequest(`/visites/${id}`, { method: 'GET' });
  },

  cancelVisit: async (id: number | string): Promise<ApiResponse<VisiteBackendItem>> => {
    return apiRequest(`/visites/${id}/annuler`, { method: 'POST' });
  },
};

/**
 * Notifications internes & Jetons Push.
 */
export const notificationsApi = {
  list: async (page = 1, perPage = 20): Promise<ApiResponse<NotificationInterneItem[]>> => {
    return apiRequest(`/notifications?page=${page}&per_page=${perPage}&_t=${Date.now()}`, {
      method: 'GET',
      cache: 'no-store',
      headers: { 'Cache-Control': 'no-cache' },
    });
  },

  markRead: async (id: number): Promise<ApiResponse<any>> => {
    return apiRequest(`/notifications/${id}/lire`, { method: 'POST' });
  },

  markAllRead: async (): Promise<ApiResponse<any>> => {
    return apiRequest('/notifications/tout-lire', { method: 'POST' });
  },

  registerDeviceToken: async (payload: {
    token: string;
    platform?: 'android' | 'ios' | 'web';
    device_name?: string;
  }): Promise<ApiResponse<any>> => {
    return apiRequest('/user/device-token', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },

  deleteDeviceToken: async (token?: string): Promise<ApiResponse<any>> => {
    return apiRequest('/user/device-token', {
      method: 'DELETE',
      body: token ? JSON.stringify({ token }) : undefined,
    });
  },
};

/**
 * Administration, Gouvernance, Opérations (Briques A-E) & Technique.
 */
export const adminApi = {
  // Centre de supervision unifié Super Admin Principal
  getSuperAdminDashboard: async (filters?: {
    period?: SuperAdminDashboardPeriod;
    date_debut?: string;
    date_fin?: string;
    activity_page?: number;
    activity_per_page?: number;
  }): Promise<ApiResponse<SuperAdminDashboardOverview> & Partial<SuperAdminDashboardOverview>> => {
    return apiRequest(`/admin/dashboard/super-admin${buildQuery(filters || {})}`, { method: 'GET' });
  },

  // Zones
  getZones: async (filters?: { is_active?: boolean; commune?: string }): Promise<ApiResponse<ZoneSummary[]>> => {
    return apiRequest(`/admin/zones${buildQuery(filters || {})}`, { method: 'GET' });
  },
  getZoneChefs: async (zoneId: number): Promise<ApiResponse<import('@/types/api').ZoneChefItem[]>> => {
    return apiRequest(`/admin/zones/${zoneId}/chefs-de-zone`, { method: 'GET' });
  },
  createZone: async (payload: {
    nom: string;
    departement: string;
    commune: string;
    code: string;
    description?: string;
    is_active?: boolean;
  }): Promise<ApiResponse<ZoneSummary>> => {
    return apiRequest('/admin/zones', { method: 'POST', body: JSON.stringify(payload) });
  },
  updateZone: async (id: number, payload: Partial<ZoneSummary>): Promise<ApiResponse<ZoneSummary>> => {
    return apiRequest(`/admin/zones/${id}`, { method: 'PATCH', body: JSON.stringify(payload) });
  },

  // Utilisateurs RBAC
  getUsers: async (filters?: { statut?: string; role?: string; zone_id?: number; page?: number }): Promise<ApiResponse<PaginatedPayload<AdminUserItem>>> => {
    return apiRequest(`/admin/utilisateurs${buildQuery(filters || {})}`, { method: 'GET' });
  },
  createUser: async (payload: {
    name: string;
    prenom: string;
    email: string;
    telephone: string;
    password: string;
    role: 'Super Admin Technique' | 'Secrétaire' | 'Responsable de zone';
    zone_id?: number | null;
  }): Promise<ApiResponse<AdminUserItem>> => {
    return apiRequest('/admin/utilisateurs', { method: 'POST', body: JSON.stringify(payload) });
  },
  updateUserRoleZone: async (
    id: number,
    payload: { role?: string; zone_id?: number | null }
  ): Promise<ApiResponse<AdminUserItem>> => {
    return apiRequest(`/admin/utilisateurs/${id}/role-zone`, {
      method: 'PATCH',
      body: JSON.stringify(payload),
    });
  },
  updateUserStatut: async (
    id: number,
    payload: { statut: 'actif' | 'suspendu'; motif?: string }
  ): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/utilisateurs/${id}/statut`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },

  // Audit logs
  getAuditLogs: async (filters?: {
    action?: string;
    module?: string;
    search?: string;
    page?: number;
    per_page?: number;
  }): Promise<ApiResponse<PaginatedPayload<AuditLogItem>>> => {
    return apiRequest(`/admin/audit-logs${buildQuery(filters || {})}`, { method: 'GET' });
  },

  // Phase 2 : Démasquage & Coordonnées tracées
  demanderDemasquage: async (payload: {
    type_dossier: 'visite' | 'demande_client';
    dossier_id: number;
    motif: string;
    justification: string;
  }): Promise<ApiResponse<DemandeDemasquageItem>> => {
    return apiRequest('/admin/demasquages/demander', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },
  mesDemandesDemasquage: async (page = 1): Promise<ApiResponse<PaginatedPayload<DemandeDemasquageItem>>> => {
    return apiRequest(`/admin/demasquages/mes-demandes?page=${page}`, { method: 'GET' });
  },
  enAttenteDemasquage: async (page = 1): Promise<ApiResponse<PaginatedPayload<DemandeDemasquageItem>>> => {
    return apiRequest(`/admin/demasquages/en-attente?page=${page}`, { method: 'GET' });
  },
  approuverDemasquage: async (id: number, dureeMinutes = 120): Promise<ApiResponse<DemandeDemasquageItem>> => {
    return apiRequest(`/admin/demasquages/${id}/approuver`, {
      method: 'POST',
      body: JSON.stringify({ duree_minutes: dureeMinutes }),
    });
  },
  refuserDemasquage: async (id: number, motifRefus: string): Promise<ApiResponse<DemandeDemasquageItem>> => {
    return apiRequest(`/admin/demasquages/${id}/refuser`, {
      method: 'POST',
      body: JSON.stringify({ motif_refus: motifRefus }),
    });
  },
  revoquerDemasquage: async (id: number): Promise<ApiResponse<DemandeDemasquageItem>> => {
    return apiRequest(`/admin/demasquages/${id}/revoquer`, { method: 'POST' });
  },
  getDossierCoordonnees: async (
    type: 'visite' | 'demande_client',
    id: number
  ): Promise<ApiResponse<CoordonneesUnmaskedData>> => {
    return apiRequest(`/admin/dossiers/${type}/${id}/coordonnees`, { method: 'GET' });
  },

  // Brique A : Modération catalogue & Tous les posts (Clients & Agents)
  getAllProprietes: async (filters?: {
    author_role?: 'all' | 'client' | 'agent' | 'staff' | string;
    status?: string;
    search?: string;
    page?: number;
    per_page?: number;
  }): Promise<ApiResponse<BackendProperty[]>> => {
    return apiRequest(`/admin/proprietes${buildQuery(filters || {})}`, { method: 'GET' });
  },
  getProprietesEnAttente: async (page = 1): Promise<ApiResponse<BackendProperty[]>> => {
    return apiRequest(`/admin/proprietes/en-attente?page=${page}`, { method: 'GET' });
  },
  validerPropriete: async (id: number): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/proprietes/${id}/valider`, { method: 'POST' });
  },
  rejeterPropriete: async (id: number, motif: string): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/proprietes/${id}/rejeter`, {
      method: 'POST',
      body: JSON.stringify({ motif }),
    });
  },
  getProprieteDocuments: async (id: number): Promise<ApiResponse<PropertyDocumentItem[]>> => {
    return apiRequest(`/admin/proprietes/${id}/documents`, { method: 'GET' });
  },
  marquerProprieteConclue: async (id: number): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/proprietes/${id}/marquer-conclu`, { method: 'POST' });
  },

  // Brique B : Visites Admin & Opérations
  getAdminVisites: async (filters?: {
    status?: string;
    zone_id?: number | string;
    agent_id?: number | string;
    search?: string;
    period?: string;
    date_debut?: string;
    date_fin?: string;
    page?: number;
    per_page?: number;
  }): Promise<ApiResponse<PaginatedPayload<AdminVisiteItem>> & { stats?: import('@/types/api').VisitesStats }> => {
    return apiRequest(`/admin/visites${buildQuery(filters || {})}`, { method: 'GET' });
  },
  getAdminVisite: async (id: number): Promise<ApiResponse<AdminVisiteItem>> => {
    return apiRequest(`/admin/visites/${id}`, { method: 'GET' });
  },
  getVisiteHistorique: async (id: number): Promise<ApiResponse<import('@/types/api').DossierAuditLogEntry[]>> => {
    return apiRequest(`/admin/visites/${id}/historique`, { method: 'GET' });
  },
  updateAdminVisiteStatut: async (id: number, status: string, motif?: string): Promise<ApiResponse<AdminVisiteItem>> => {
    return apiRequest(`/admin/visites/${id}/statut`, {
      method: 'PATCH',
      body: JSON.stringify({ status, motif }),
    });
  },
  assignerZoneVisite: async (
    id: number,
    zoneId: number,
    chefZoneId: number,
    targetAgentId?: number | null
  ): Promise<ApiResponse<AdminVisiteItem>> => {
    return apiRequest(`/admin/visites/${id}/assigner-zone`, {
      method: 'POST',
      body: JSON.stringify({
        zone_id: zoneId,
        chef_zone_id: chefZoneId,
        target_agent_id: targetAgentId ?? null,
      }),
    });
  },
  planifierVisite: async (
    id: number,
    payload: { scheduled_date: string; instructions_itineraire?: string; target_agent_id?: number | null }
  ): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/visites/${id}/planifier`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },
  saisirCompteRendu: async (id: number, compteRendu: string): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/visites/${id}/compte-rendu`, {
      method: 'POST',
      body: JSON.stringify({ compte_rendu: compteRendu }),
    });
  },
  cloturerVisite: async (
    id: number,
    issue: 'succes_offre' | 'sans_suite' | 'client_absent' | 'autre',
    motif?: string
  ): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/visites/${id}/cloturer`, {
      method: 'POST',
      body: JSON.stringify({ issue, motif }),
    });
  },
  escaladerOffreVisite: async (
    id: number,
    commentaires: string,
    offreMontant?: number
  ): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/visites/${id}/escalader-offre`, {
      method: 'POST',
      body: JSON.stringify({ commentaires, offre_montant: offreMontant }),
    });
  },

  // Centre de supervision globale Super Administrateur
  getSupervisionNotifications: async (params?: {
    category?: import('@/types/api').SupervisionNotificationCategory;
    unread_only?: boolean;
    since_id?: number;
    page?: number;
    per_page?: number;
  }): Promise<
    ApiResponse<NotificationInterneItem[]> & {
      counts?: import('@/types/api').SupervisionNotificationsCounts;
      sidebar_badges?: import('@/types/api').SuperAdminSidebarBadges;
      latest_id?: number;
      latest_unread?: NotificationInterneItem | null;
    }
  > => {
    const query = buildQuery({ ...(params || {}), _t: Date.now() });
    return apiRequest(`/super-admin/supervision/notifications${query}`, {
      method: 'GET',
      cache: 'no-store',
      headers: { 'Cache-Control': 'no-cache' },
    });
  },
  getSupervisionPublication: async (
    id: number
  ): Promise<ApiResponse<import('@/types/api').SupervisionPublicationDetail>> => {
    return apiRequest(`/super-admin/supervision/publications/${id}`, { method: 'GET' });
  },
  getSupervisionVisite: async (
    id: number
  ): Promise<ApiResponse<import('@/types/api').SupervisionVisiteDetail>> => {
    return apiRequest(`/super-admin/supervision/visites/${id}`, { method: 'GET' });
  },
  getSupervisionDemande: async (
    id: number
  ): Promise<ApiResponse<import('@/types/api').SupervisionDemandeDetail>> => {
    return apiRequest(`/super-admin/supervision/demandes/${id}`, { method: 'GET' });
  },

  // Brique C : Demandes Clients & Matching
  getOperationalAgents: async (): Promise<ApiResponse<import('@/types/api').OperationalAgentItem[]>> => {
    return apiRequest('/admin/visites-demandes/agents', { method: 'GET' });
  },
  getAdminDemandes: async (filters?: {
    status?: string;
    workflow_status?: string;
    property_type?: string;
    transaction_type?: string;
    gestionnaire_id?: number | string;
    zone_id?: number | string;
    search?: string;
    period?: string;
    date_debut?: string;
    date_fin?: string;
    page?: number;
    per_page?: number;
  }): Promise<ApiResponse<PaginatedPayload<AdminDemandeClientItem>> & { stats?: import('@/types/api').DemandesStats }> => {
    return apiRequest(`/admin/demandes-clients${buildQuery(filters || {})}`, { method: 'GET' });
  },
  getAdminDemande: async (id: number): Promise<ApiResponse<AdminDemandeClientItem>> => {
    return apiRequest(`/admin/demandes-clients/${id}`, { method: 'GET' });
  },
  getDemandeHistorique: async (id: number): Promise<ApiResponse<import('@/types/api').DossierAuditLogEntry[]>> => {
    return apiRequest(`/admin/demandes-clients/${id}/historique`, { method: 'GET' });
  },
  prendreEnChargeDemande: async (
    id: number,
    options?: { gestionnaire_id?: number; force_reassign?: boolean }
  ): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/demandes-clients/${id}/prendre-en-charge`, {
      method: 'POST',
      body: options ? JSON.stringify(options) : undefined,
    });
  },
  getMatchingBiens: async (
    id: number
  ): Promise<
    ApiResponse<{
      biens_suggeres: MatchingPropertySuggestion[];
      biens_associes?: import('@/types/api').AssociatedPropertySummary[];
      total_biens_compatibles: number;
      criteres_recherche?: Record<string, any>;
    }>
  > => {
    return apiRequest(`/admin/demandes-clients/${id}/matching-biens`, { method: 'GET' });
  },
  associerBienDemande: async (
    id: number,
    proprieteIdOrIds: number | number[],
    options?: { note_agent?: string; notifier_client?: boolean }
  ): Promise<ApiResponse<any>> => {
    const payload: Record<string, any> = Array.isArray(proprieteIdOrIds)
      ? { propriete_ids: proprieteIdOrIds }
      : { propriete_id: proprieteIdOrIds };
    if (options?.note_agent) payload.note_agent = options.note_agent;
    if (typeof options?.notifier_client === 'boolean') payload.notifier_client = options.notifier_client;
    return apiRequest(`/admin/demandes-clients/${id}/associer-bien`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },
  cloturerDemande: async (
    id: number,
    motifCloture: 'satisfaite' | 'abandonnee_client' | 'delai_depasse',
    motifDetails?: string
  ): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/demandes-clients/${id}/cloturer`, {
      method: 'POST',
      body: JSON.stringify({
        motif_cloture: motifCloture,
        ...(motifDetails ? { motif_details: motifDetails } : {}),
      }),
    });
  },

  // Brique D : KYC Agents Mobiliers
  getAgents: async (filters?: { statut?: string; verifie?: boolean; page?: number }): Promise<ApiResponse<AgentKycItem[]>> => {
    return apiRequest(`/admin/agents-mobiliers${buildQuery(filters || {})}`, { method: 'GET' });
  },
  getAgentDossier: async (id: number): Promise<ApiResponse<AgentKycDossier>> => {
    return apiRequest(`/admin/agents-mobiliers/${id}/dossier`, { method: 'GET' });
  },
  approuverAgent: async (id: number): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/agents-mobiliers/${id}/approuver`, { method: 'POST' });
  },
  suspendreAgent: async (id: number): Promise<ApiResponse<any>> => {
    return apiRequest(`/admin/agents-mobiliers/${id}/suspendre`, { method: 'POST' });
  },

  // Brique E : Métriques opérationnelles
  getOperationsGlobales: async (): Promise<ApiResponse<OperationalMetricsData>> => {
    return apiRequest('/admin/metriques/operations-globales', { method: 'GET' });
  },
  getZonePerformance: async (zoneId?: number): Promise<ApiResponse<ZonePerformanceData>> => {
    return apiRequest(`/admin/metriques/zone-performance${buildQuery({ zone_id: zoneId })}`, {
      method: 'GET',
    });
  },

  // Santé Système, Webhooks, Notifications DLQ & Sécurité
  getSystemHealth: async (): Promise<ApiResponse<SystemHealthReport>> => {
    return apiRequest('/tech/system-health', { method: 'GET' });
  },
  getWebhooksHealth: async (): Promise<ApiResponse<WebhookHealthReport>> => {
    return apiRequest('/tech/webhooks/health', { method: 'GET' });
  },
  getTechNotificationLogs: async (filters?: { statut?: string; canal?: string; page?: number }): Promise<ApiResponse<TechNotificationLogItem[]>> => {
    return apiRequest(`/tech/notifications/logs${buildQuery(filters || {})}`, { method: 'GET' });
  },
  relancerTechNotification: async (id: number): Promise<ApiResponse<any>> => {
    return apiRequest(`/tech/notifications/${id}/relancer`, { method: 'POST' });
  },
  revoquerTousDemasquages: async (motif?: string): Promise<ApiResponse<any>> => {
    return apiRequest('/admin/securite/revoquer-tous-demasquages', {
      method: 'POST',
      body: JSON.stringify({ motif }),
    });
  },
  getSecurityAlertes: async (page = 1): Promise<ApiResponse<AuditLogItem[]>> => {
    return apiRequest(`/admin/securite/alertes?page=${page}`, { method: 'GET' });
  },
  getSettings: async (): Promise<ApiResponse<AdminSettingsResponse>> => {
    return apiRequest('/admin/settings', { method: 'GET' });
  },
  updateSettings: async (
    settings: Array<{ cle: string; valeur: string | number | boolean }>
  ): Promise<ApiResponse<{ updated: Array<{ cle: string; valeur: any; groupe: string }>; public_config: PublicPlatformConfig }>> => {
    return apiRequest('/admin/settings', {
      method: 'PATCH',
      body: JSON.stringify({ settings }),
    });
  },
};

/**
 * Coffre-Fort Financier & Retraits OTP (Super Admin Principal uniquement).
 */
export const financeApi = {
  getTableauDeBord: async (): Promise<ApiResponse<Record<string, any>>> => {
    return apiRequest('/finance/tableau-de-bord', { method: 'GET' });
  },
  getTransactions: async (filters?: {
    type_mouvement?: string;
    categorie?: string;
    page?: number;
  }): Promise<ApiResponse<PaginatedPayload<GrandLivreEntry>>> => {
    return apiRequest(`/finance/transactions${buildQuery(filters || {})}`, { method: 'GET' });
  },
  exportTransactions: async (): Promise<ApiResponse<GrandLivreEntry[]>> => {
    return apiRequest('/finance/transactions/export', { method: 'GET' });
  },
  getWebhooks: async (page = 1): Promise<ApiResponse<PaginatedPayload<any>>> => {
    return apiRequest(`/finance/webhooks?page=${page}`, { method: 'GET' });
  },
  getRetraits: async (page = 1): Promise<ApiResponse<PaginatedPayload<RetraitItem>>> => {
    return apiRequest(`/finance/retraits?page=${page}`, { method: 'GET' });
  },
  initierRetrait: async (
    montant: number,
    typeCompte: 'mobile_money' | 'virement_bancaire' = 'mobile_money'
  ): Promise<ApiResponse<any>> => {
    return apiRequest('/finance/retraits/initier', {
      method: 'POST',
      body: JSON.stringify({ montant, type_compte: typeCompte }),
    });
  },
  confirmerOtpRetrait: async (id: number, codeOtp: string): Promise<ApiResponse<any>> => {
    return apiRequest(`/finance/retraits/${id}/confirmer-otp`, {
      method: 'POST',
      body: JSON.stringify({ code_otp: codeOtp }),
    });
  },
  annulerRetrait: async (id: number, motif?: string): Promise<ApiResponse<any>> => {
    return apiRequest(`/finance/retraits/${id}/annuler`, {
      method: 'POST',
      body: JSON.stringify({ motif }),
    });
  },
  getNotificationsAudit: async (filters?: { canal?: string; statut?: string; page?: number }): Promise<ApiResponse<any[]>> => {
    return apiRequest(`/finance/notifications/audit${buildQuery(filters || {})}`, { method: 'GET' });
  },
  verifierIntegrite: async (): Promise<ApiResponse<Record<string, any>>> => {
    return apiRequest('/finance/securite/verifier-integrite', { method: 'POST' });
  },
  gelerRetraits: async (motif: string): Promise<ApiResponse<any>> => {
    return apiRequest('/finance/securite/geler-retraits', {
      method: 'POST',
      body: JSON.stringify({ motif }),
    });
  },
  degelerRetraits: async (): Promise<ApiResponse<any>> => {
    return apiRequest('/finance/securite/degeler-retraits', { method: 'POST' });
  },
  getSecurityStatut: async (): Promise<ApiResponse<{ retraits_geles: boolean }>> => {
    return apiRequest('/finance/securite/statut', { method: 'GET' });
  },
};

/**
 * Actions sur biens (Demande de visite, Prise de RDV, Contact) & Formulaire client / Dashboard Agent.
 */
export const inquiriesApi = {
  create: async (payload: PropertyInquiryPayload): Promise<ApiResponse<PropertyInquiryItem>> => {
    const endpoint = payload.property_id
      ? `/proprietes/${payload.property_id}/inquiries`
      : '/inquiries';
    return apiRequest(endpoint, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  },

  getMyInquiries: async (filters?: {
    type?: string;
    status?: string;
    page?: number;
    per_page?: number;
  }): Promise<ApiResponse<PaginatedPayload<PropertyInquiryItem>>> => {
    const query = buildQuery(filters || {});
    return apiRequest(`/mes-inquiries${query}`, { method: 'GET' });
  },

  getAgentDashboard: async (): Promise<ApiResponse<AgentDashboardData>> => {
    return apiRequest('/agent/dashboard', { method: 'GET' });
  },

  updateStatus: async (
    id: number,
    status: 'nouveau' | 'en_cours' | 'confirme' | 'traite' | 'annule'
  ): Promise<ApiResponse<PropertyInquiryItem>> => {
    return apiRequest(`/inquiries/${id}/statut`, {
      method: 'PATCH',
      body: JSON.stringify({ status }),
    });
  },
};
