import { Image } from 'expo-image';
import {
  Bell,
  Building2,
  Calendar,
  CalendarCheck,
  CheckCheck,
  CheckCircle2,
  Download,
  ExternalLink,
  Eye,
  FileText,
  History,
  Mail,
  MapPin,
  Phone,
  RefreshCw,
  Search,
  ShieldCheck,
  User as UserIcon,
  X,
  XCircle,
} from 'lucide-react-native';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
  ActivityIndicator,
  AppState,
  Modal,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';

import { useAuth } from '@/context/auth-context';
import {
  adminApi,
  getStorageBaseUrl,
  notificationsApi,
  propertyDocumentsApi,
} from '@/services/api';
import { NotificationSoundService } from '@/services/notification-sound-service';
import type {
  NotificationInterneItem,
  SuperAdminSidebarBadges,
  SupervisionDemandeDetail,
  SupervisionNotificationCategory,
  SupervisionNotificationsCounts,
  SupervisionPublicationDetail,
  SupervisionUserProfile,
  SupervisionVisiteDetail,
} from '@/types/api';
import { formatFcfa, formatRentalPeriodSuffix, resolveStorageUrl } from '@/types/property';
import { showMessage } from '@/utils/dialog';
import { getStatusDisplay } from '@/utils/validation';

export type SupervisionInspectionTarget = {
  type: 'publication' | 'visite' | 'demande';
  id: number;
};

const POLL_INTERVAL_MS = 4000;

const CATEGORY_META: Record<
  SupervisionNotificationCategory,
  { label: string; color: string; bg: string; border: string }
> = {
  all: { label: 'Toutes', color: '#0F172A', bg: '#F1F5F9', border: '#CBD5E1' },
  publications: { label: 'Publications', color: '#047857', bg: '#ECFDF5', border: '#A7F3D0' },
  visites: { label: 'Visites physiques', color: '#B45309', bg: '#FFFBEB', border: '#FDE68A' },
  recherches: { label: 'Recherches', color: '#4338CA', bg: '#EEF2FF', border: '#C7D2FE' },
};

function getCategoryStyle(category?: string) {
  if (category === 'publications') return CATEGORY_META.publications;
  if (category === 'visites') return CATEGORY_META.visites;
  if (category === 'recherches') return CATEGORY_META.recherches;
  return CATEGORY_META.all;
}

function getCategoryIcon(category?: string, color = '#0F172A') {
  if (category === 'publications') return <Building2 size={14} color={color} strokeWidth={2.2} />;
  if (category === 'visites') return <CalendarCheck size={14} color={color} strokeWidth={2.2} />;
  if (category === 'recherches') return <Search size={14} color={color} strokeWidth={2.2} />;
  return <Bell size={14} color={color} strokeWidth={2.2} />;
}

/* ============================================================================
 * 1. BOUTON CLOCHE + CENTRE DE NOTIFICATIONS TEMPS RÉEL SUPER ADMIN
 * ========================================================================== */
export function SuperAdminNotificationBell({
  onInspect,
  onNavigateSection,
  onSidebarBadgesChange,
  refreshTrigger = 0,
  compact = false,
  darkVariant = false,
}: {
  onInspect: (target: SupervisionInspectionTarget) => void;
  onNavigateSection?: (section: 'moderation' | 'visites' | 'demasquages' | 'equipe') => void;
  onSidebarBadgesChange?: (badges: SuperAdminSidebarBadges) => void;
  refreshTrigger?: number;
  compact?: boolean;
  darkVariant?: boolean;
}) {
  const { markNotificationAsRead, markAllNotificationsAsRead } = useAuth();
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [category, setCategory] = useState<SupervisionNotificationCategory>('all');
  const [unreadOnly, setUnreadOnly] = useState(false);
  const [loading, setLoading] = useState(false);
  const [items, setItems] = useState<NotificationInterneItem[]>([]);
  const [counts, setCounts] = useState<SupervisionNotificationsCounts>({
    total_unread: 0,
    publications_unread: 0,
    visites_unread: 0,
    recherches_unread: 0,
    autres_unread: 0,
    total: 0,
  });
  const [liveToast, setLiveToast] = useState<NotificationInterneItem | null>(null);
  const [hasNewPulse, setHasNewPulse] = useState(false);
  const latestIdRef = useRef<number>(0);
  const initializedRef = useRef(false);
  const requestSeqRef = useRef(0);
  const categoryRef = useRef<SupervisionNotificationCategory>('all');
  const unreadOnlyRef = useRef(false);
  const onSidebarBadgesChangeRef = useRef(onSidebarBadgesChange);
  const toastTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);

  useEffect(() => {
    onSidebarBadgesChangeRef.current = onSidebarBadgesChange;
  }, [onSidebarBadgesChange]);

  const fetchNotifications = useCallback(
    async (opts?: { silent?: boolean; cat?: SupervisionNotificationCategory; unread?: boolean }) => {
      const targetCat = opts?.cat ?? categoryRef.current;
      const targetUnread = opts?.unread ?? unreadOnlyRef.current;
      const seq = ++requestSeqRef.current;
      if (!opts?.silent) setLoading(true);
      try {
        const res = await adminApi.getSupervisionNotifications({
          category: targetCat,
          unread_only: targetUnread || undefined,
          per_page: 30,
        });

        // Ignore toute réponse obsolète doublée par une requête plus récente
        if (seq !== requestSeqRef.current) {
          return;
        }

        if (res.success && Array.isArray(res.data)) {
          setItems(res.data);
          if (res.counts) {
            const totalUnread = Number(res.counts.total_unread ?? 0);
            setCounts({
              total_unread: totalUnread,
              publications_unread: Number(res.counts.publications_unread ?? 0),
              visites_unread: Number(res.counts.visites_unread ?? 0),
              recherches_unread: Number(res.counts.recherches_unread ?? 0),
              autres_unread: Number(res.counts.autres_unread ?? 0),
              total: Number(res.counts.total ?? 0),
            });
            NotificationSoundService.syncUnreadCount(totalUnread);
          }
          if (res.sidebar_badges) {
            onSidebarBadgesChangeRef.current?.(res.sidebar_badges);
          }

          const newLatestId = Number(res.latest_id ?? 0);
          if (initializedRef.current && newLatestId > latestIdRef.current) {
            const newest =
              (res.latest_unread && res.latest_unread.id > latestIdRef.current
                ? res.latest_unread
                : null) ||
              res.data.find((n) => !n.lu && n.id > latestIdRef.current) ||
              res.latest_unread ||
              res.data[0];
            if (newest) {
              setHasNewPulse(true);
              setLiveToast(newest);
              void NotificationSoundService.notifyNewNotification(newest.id);
              if (toastTimerRef.current) clearTimeout(toastTimerRef.current);
              toastTimerRef.current = setTimeout(() => setLiveToast(null), 7000);
            }
          }
          if (newLatestId > 0) {
            latestIdRef.current = Math.max(latestIdRef.current, newLatestId);
          }
          initializedRef.current = true;
        }
      } finally {
        if (!opts?.silent && seq === requestSeqRef.current) {
          setLoading(false);
        }
      }
    },
    []
  );

  // Chargement initial + polling temps réel stable (sans rechargement) + refresh focus/onglet/app
  useEffect(() => {
    void fetchNotifications({ silent: false });
    const interval = setInterval(() => {
      void fetchNotifications({ silent: true });
    }, POLL_INTERVAL_MS);

    const onRefreshImmediate = () => {
      if (Platform.OS === 'web' && typeof document !== 'undefined' && document.hidden) {
        return;
      }
      void fetchNotifications({ silent: true });
    };

    if (Platform.OS === 'web' && typeof window !== 'undefined') {
      window.addEventListener('focus', onRefreshImmediate);
      document.addEventListener('visibilitychange', onRefreshImmediate);
    }
    const appStateSub = AppState.addEventListener('change', (state) => {
      if (state === 'active') {
        void fetchNotifications({ silent: true });
      }
    });

    return () => {
      clearInterval(interval);
      if (toastTimerRef.current) clearTimeout(toastTimerRef.current);
      if (Platform.OS === 'web' && typeof window !== 'undefined') {
        window.removeEventListener('focus', onRefreshImmediate);
        document.removeEventListener('visibilitychange', onRefreshImmediate);
      }
      appStateSub.remove();
    };
  }, [fetchNotifications]);

  // Synchronisation immédiate lorsque le portail signale une action locale (publication, modération, navigation)
  useEffect(() => {
    if (refreshTrigger > 0) {
      void fetchNotifications({ silent: true });
    }
  }, [refreshTrigger, fetchNotifications]);

  const resolveInspectionTarget = (
    notif: NotificationInterneItem
  ): SupervisionInspectionTarget | null => {
    const entityType = notif.data?.entity_type;
    const entityId = Number(notif.data?.entity_id ?? notif.data?.visite_id ?? 0);
    if (
      (entityType === 'publication' || entityType === 'visite' || entityType === 'demande') &&
      entityId > 0
    ) {
      return { type: entityType, id: entityId };
    }
    return null;
  };

  const resolveFallbackSection = (
    notif: NotificationInterneItem
  ): 'moderation' | 'visites' | 'demasquages' | 'equipe' | null => {
    const entityType = notif.data?.entity_type;
    if (entityType === 'demasquage') return 'demasquages';
    if (entityType === 'kyc') return 'equipe';
    if (entityType === 'inquiry') return 'visites';
    return null;
  };

  const handleMarkSingleRead = async (notif: NotificationInterneItem) => {
    if (notif.lu) return;
    const res = await markNotificationAsRead(notif.id);
    if (res.success) {
      setItems((prev) => prev.map((n) => (n.id === notif.id ? { ...n, lu: true } : n)));
      setCounts((prev) => ({
        ...prev,
        total_unread:
          res.nonLues !== undefined ? res.nonLues : Math.max(0, prev.total_unread - 1),
        publications_unread:
          notif.category === 'publications'
            ? Math.max(0, prev.publications_unread - 1)
            : prev.publications_unread,
        visites_unread:
          notif.category === 'visites'
            ? Math.max(0, prev.visites_unread - 1)
            : prev.visites_unread,
        recherches_unread:
          notif.category === 'recherches'
            ? Math.max(0, prev.recherches_unread - 1)
            : prev.recherches_unread,
        autres_unread:
          notif.category === 'autres'
            ? Math.max(0, (prev.autres_unread ?? 0) - 1)
            : prev.autres_unread,
      }));
    }
    await fetchNotifications({ silent: true });
  };

  const handleMarkAllRead = async () => {
    const res = await markAllNotificationsAsRead();
    if (res.success) {
      setHasNewPulse(false);
      setItems((prev) => prev.map((n) => ({ ...n, lu: true })));
      setCounts((prev) => ({
        ...prev,
        total_unread: 0,
        publications_unread: 0,
        visites_unread: 0,
        recherches_unread: 0,
        autres_unread: 0,
      }));
    }
    await fetchNotifications({ silent: true });
  };

  const handleOpenNotificationItem = async (notif: NotificationInterneItem) => {
    if (!notif.lu) {
      await handleMarkSingleRead(notif);
    }
    const target = resolveInspectionTarget(notif);
    const fallbackSection = resolveFallbackSection(notif);
    setLiveToast(null);
    setDrawerOpen(false);
    if (target) {
      onInspect(target);
    } else if (fallbackSection) {
      onNavigateSection?.(fallbackSection);
    }
  };

  const handleSwitchCategory = (next: SupervisionNotificationCategory) => {
    categoryRef.current = next;
    setCategory(next);
    void fetchNotifications({ silent: false, cat: next });
  };

  const handleToggleUnreadOnly = () => {
    const next = !unreadOnlyRef.current;
    unreadOnlyRef.current = next;
    setUnreadOnly(next);
    void fetchNotifications({ silent: false, unread: next });
  };

  return (
    <>
      <Pressable
        accessibilityLabel="Notifications de supervision"
        onPress={() => {
          setHasNewPulse(false);
          setDrawerOpen(true);
          void fetchNotifications({ silent: false });
        }}
        style={[
          styles.bellBtn,
          darkVariant && styles.bellBtnDark,
          hasNewPulse && styles.bellBtnAlert,
          Platform.OS === 'web' ? ({ cursor: 'pointer' } as any) : null,
        ]}>
        <Bell
          size={15}
          color={darkVariant ? '#F8FAFC' : hasNewPulse ? '#047857' : '#0F172A'}
          strokeWidth={2.2}
        />
        {!compact && (
          <Text style={[styles.bellText, darkVariant && { color: '#F8FAFC' }]}>Notifs</Text>
        )}
        {counts.total_unread > 0 && (
          <View style={styles.bellBadge}>
            <Text style={styles.bellBadgeText}>
              {counts.total_unread > 99 ? '99+' : counts.total_unread}
            </Text>
          </View>
        )}
      </Pressable>

      {/* Bandeau non-bloquant lorsqu'une nouvelle notification arrive en temps réel */}
      {liveToast && !drawerOpen && (
        <View style={styles.liveToastWrap}>
          <Pressable
            onPress={() => void handleOpenNotificationItem(liveToast)}
            style={styles.liveToastCard}>
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, flex: 1 }}>
              <View style={styles.liveToastDot} />
              <View style={{ flex: 1, gap: 2 }}>
                <Text style={styles.liveToastTitle} numberOfLines={1}>
                  {liveToast.titre}
                </Text>
                <Text style={styles.liveToastSub} numberOfLines={2}>
                  {liveToast.message}
                </Text>
              </View>
            </View>
            <Pressable
              onPress={(e) => {
                e.stopPropagation();
                setLiveToast(null);
              }}
              hitSlop={8}>
              <X size={16} color="#94A3B8" />
            </Pressable>
          </Pressable>
        </View>
      )}

      {/* Tiroir / Modale du Centre de Notifications de Supervision */}
      <Modal
        visible={drawerOpen}
        transparent
        animationType="fade"
        onRequestClose={() => setDrawerOpen(false)}>
        <View style={styles.modalBackdrop}>
          <View style={styles.notifDrawerCard}>
            <View style={styles.modalHeader}>
              <View style={{ flex: 1, gap: 2 }}>
                <Text style={styles.modalTitle}>Centre de Supervision — Notifications</Text>
                <Text style={styles.modalSub}>
                  {counts.total_unread} non lue{counts.total_unread > 1 ? 's' : ''} • Actualisation
                  automatique active
                </Text>
              </View>
              <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                <Pressable
                  onPress={() => void fetchNotifications({ silent: false })}
                  style={styles.iconCircleBtn}
                  accessibilityLabel="Actualiser">
                  <RefreshCw size={15} color="#0F172A" />
                </Pressable>
                <Pressable
                  onPress={() => setDrawerOpen(false)}
                  style={styles.iconCircleBtn}
                  accessibilityLabel="Fermer">
                  <X size={16} color="#0F172A" />
                </Pressable>
              </View>
            </View>

            {/* Catégories visuellement distinctes */}
            <ScrollView
              horizontal
              showsHorizontalScrollIndicator={false}
              contentContainerStyle={styles.catRow}>
              {(
                [
                  { k: 'all', badge: counts.total_unread },
                  { k: 'publications', badge: counts.publications_unread },
                  { k: 'visites', badge: counts.visites_unread },
                  { k: 'recherches', badge: counts.recherches_unread },
                ] as const
              ).map((tab) => {
                const meta = CATEGORY_META[tab.k];
                const active = category === tab.k;
                return (
                  <Pressable
                    key={tab.k}
                    onPress={() => handleSwitchCategory(tab.k)}
                    style={[
                      styles.catPill,
                      {
                        backgroundColor: active ? meta.color : meta.bg,
                        borderColor: active ? meta.color : meta.border,
                      },
                    ]}>
                    {getCategoryIcon(tab.k, active ? '#FFFFFF' : meta.color)}
                    <Text
                      style={[
                        styles.catPillText,
                        { color: active ? '#FFFFFF' : meta.color },
                      ]}>
                      {meta.label}
                    </Text>
                    {tab.badge > 0 && (
                      <View
                        style={[
                          styles.catBadge,
                          { backgroundColor: active ? 'rgba(255,255,255,0.22)' : meta.color },
                        ]}>
                        <Text style={styles.catBadgeText}>{tab.badge}</Text>
                      </View>
                    )}
                  </Pressable>
                );
              })}
            </ScrollView>

            {/* Barre d'actions : Non lues uniquement / Tout marquer lu */}
            <View style={styles.toolbarRow}>
              <Pressable
                onPress={handleToggleUnreadOnly}
                style={[styles.toggleChip, unreadOnly && styles.toggleChipActive]}>
                <Text style={[styles.toggleChipText, unreadOnly && { color: '#FFFFFF' }]}>
                  {unreadOnly ? 'Non lues uniquement ✓' : 'Afficher non lues uniquement'}
                </Text>
              </Pressable>

              {counts.total_unread > 0 && (
                <Pressable onPress={() => void handleMarkAllRead()} style={styles.markAllBtn}>
                  <CheckCheck size={14} color="#047857" />
                  <Text style={styles.markAllText}>Tout marquer comme lu</Text>
                </Pressable>
              )}
            </View>

            {/* Liste chronologique avec historique conservé */}
            <ScrollView style={{ maxHeight: 460 }} contentContainerStyle={{ gap: 10 }}>
              {loading ? (
                <View style={styles.centerPad}>
                  <ActivityIndicator color="#008751" />
                  <Text style={styles.mutedText}>Chargement des alertes de supervision...</Text>
                </View>
              ) : items.length === 0 ? (
                <View style={styles.centerPad}>
                  <Text style={styles.emptyTitle}>Aucune notification dans cette catégorie</Text>
                  <Text style={styles.mutedText}>
                    Les nouvelles publications, visites et demandes de recherche apparaîtront ici automatiquement.
                  </Text>
                </View>
              ) : (
                items.map((item) => {
                  const catMeta = getCategoryStyle(item.category);
                  const target = resolveInspectionTarget(item);
                  const fallbackSection = resolveFallbackSection(item);
                  const hasAction = Boolean(target || fallbackSection);
                  const actionLabel =
                    typeof item.data?.action_label === 'string'
                      ? item.data.action_label
                      : item.category === 'publications'
                      ? 'Consulter la publication'
                      : 'Consulter la demande';

                  return (
                    <View
                      key={item.id}
                      style={[
                        styles.notifItemCard,
                        {
                          borderColor: item.lu ? '#E2E8F0' : catMeta.color,
                          backgroundColor: item.lu ? '#FFFFFF' : catMeta.bg,
                        },
                      ]}>
                      <View style={styles.notifItemTop}>
                        <View
                          style={[
                            styles.catTag,
                            { backgroundColor: catMeta.bg, borderColor: catMeta.border },
                          ]}>
                          {getCategoryIcon(item.category, catMeta.color)}
                          <Text style={[styles.catTagText, { color: catMeta.color }]}>
                            {catMeta.label}
                          </Text>
                        </View>
                        {item.data?.reference ? (
                          <Text style={styles.refPill}>{String(item.data.reference)}</Text>
                        ) : null}
                        <View style={{ flex: 1 }} />
                        {!item.lu ? (
                          <View style={styles.unreadPill}>
                            <Text style={styles.unreadPillText}>Nouveau</Text>
                          </View>
                        ) : (
                          <Text style={styles.readTag}>Lue</Text>
                        )}
                      </View>

                      <Text style={styles.notifTitle}>{item.titre}</Text>
                      <Text style={styles.notifBody}>{item.message}</Text>

                      <View style={styles.notifFooter}>
                        <Text style={styles.notifDate}>
                          {new Date(item.created_at).toLocaleString('fr-FR')}
                        </Text>
                        <View style={{ flexDirection: 'row', gap: 8, flexWrap: 'wrap' }}>
                          {!item.lu && (
                            <Pressable
                              onPress={() => void handleMarkSingleRead(item)}
                              style={styles.secondarySmallBtn}>
                              <Text style={styles.secondarySmallBtnText}>Marquer lue</Text>
                            </Pressable>
                          )}
                          {hasAction && (
                            <Pressable
                              onPress={() => void handleOpenNotificationItem(item)}
                              style={[styles.primarySmallBtn, { backgroundColor: catMeta.color }]}>
                              <ExternalLink size={12} color="#FFFFFF" />
                              <Text style={styles.primarySmallBtnText}>{actionLabel}</Text>
                            </Pressable>
                          )}
                        </View>
                      </View>
                    </View>
                  );
                })
              )}
            </ScrollView>
          </View>
        </View>
      </Modal>
    </>
  );
}

/* ============================================================================
 * 2. MODALE D'INSPECTION COMPLÈTE SUPER ADMIN (PUBLICATION / VISITE / DEMANDE)
 * ========================================================================== */
export function SuperAdminInspectionModal({
  target,
  onClose,
  onJumpToSection,
  onModerationChanged,
}: {
  target: SupervisionInspectionTarget | null;
  onClose: () => void;
  onJumpToSection?: (section: 'moderation' | 'visites' | 'demandes', entityId: number) => void;
  onModerationChanged?: () => void;
}) {
  const storageBaseUrl = getStorageBaseUrl();
  const [loading, setLoading] = useState(false);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);
  const [pubData, setPubData] = useState<SupervisionPublicationDetail | null>(null);
  const [visiteData, setVisiteData] = useState<SupervisionVisiteDetail | null>(null);
  const [demandeData, setDemandeData] = useState<SupervisionDemandeDetail | null>(null);

  const [rejectOpen, setRejectOpen] = useState(false);
  const [rejectMotif, setRejectMotif] = useState('');
  const [busyAction, setBusyAction] = useState(false);

  const loadDetail = useCallback(async () => {
    if (!target) return;
    setLoading(true);
    setErrorMsg(null);
    setPubData(null);
    setVisiteData(null);
    setDemandeData(null);
    setRejectOpen(false);
    setRejectMotif('');

    try {
      if (target.type === 'publication') {
        const res = await adminApi.getSupervisionPublication(target.id);
        if (res.success && res.data) setPubData(res.data);
        else setErrorMsg(res.message || 'Impossible de charger cette publication.');
      } else if (target.type === 'visite') {
        const res = await adminApi.getSupervisionVisite(target.id);
        if (res.success && res.data) setVisiteData(res.data);
        else setErrorMsg(res.message || 'Impossible de charger cette visite.');
      } else {
        const res = await adminApi.getSupervisionDemande(target.id);
        if (res.success && res.data) setDemandeData(res.data);
        else setErrorMsg(res.message || 'Impossible de charger cette demande.');
      }
    } finally {
      setLoading(false);
    }
  }, [target]);

  useEffect(() => {
    void loadDetail();
  }, [loadDetail]);

  const handleValidatePublication = async () => {
    if (!pubData) return;
    setBusyAction(true);
    try {
      const res = await adminApi.validerPropriete(pubData.publication.id);
      if (res.success) {
        showMessage('Publication validée', res.message || 'La publication est désormais en ligne.');
        await loadDetail();
        onModerationChanged?.();
      } else {
        showMessage('Erreur', res.message || 'Validation impossible.');
      }
    } finally {
      setBusyAction(false);
    }
  };

  const handleRejectPublication = async () => {
    if (!pubData || rejectMotif.trim().length < 5) {
      showMessage('Motif requis', 'Indiquez un motif de rejet d’au moins 5 caractères.');
      return;
    }
    setBusyAction(true);
    try {
      const res = await adminApi.rejeterPropriete(pubData.publication.id, rejectMotif.trim());
      if (res.success) {
        showMessage('Publication rejetée', res.message || 'La publication a été rejetée.');
        setRejectOpen(false);
        setRejectMotif('');
        await loadDetail();
        onModerationChanged?.();
      } else {
        showMessage('Erreur', res.message || 'Rejet impossible.');
      }
    } finally {
      setBusyAction(false);
    }
  };

  const renderUserProfileCard = (title: string, profile: SupervisionUserProfile | null) => {
    if (!profile) {
      return (
        <View style={styles.sectionBox}>
          <Text style={styles.sectionHeading}>{title}</Text>
          <Text style={styles.mutedText}>Profil utilisateur non disponible.</Text>
        </View>
      );
    }

    const initials = (profile.nom_complet || 'U')
      .split(' ')
      .filter(Boolean)
      .slice(0, 2)
      .map((s) => s[0]?.toUpperCase() || '')
      .join('');

    return (
      <View style={[styles.sectionBox, { backgroundColor: '#F8FAFC' }]}>
        <View style={styles.sectionHeaderRow}>
          <UserIcon size={15} color="#008751" />
          <Text style={styles.sectionHeading}>{title}</Text>
        </View>

        <View style={styles.profileRow}>
          {profile.photo_url ? (
            <Image source={{ uri: profile.photo_url }} style={styles.profileAvatar} contentFit="cover" />
          ) : (
            <View style={styles.profileAvatarFallback}>
              <Text style={styles.profileAvatarText}>{initials}</Text>
            </View>
          )}
          <View style={{ flex: 1, gap: 2 }}>
            <Text style={styles.profileName}>{profile.nom_complet}</Text>
            <View style={{ flexDirection: 'row', gap: 6, flexWrap: 'wrap', alignItems: 'center' }}>
              <View style={styles.roleBadge}>
                <Text style={styles.roleBadgeText}>{profile.primary_role}</Text>
              </View>
              <Text style={styles.metaSmall}>Compte #{profile.id}</Text>
              <Text style={styles.metaSmall}>• Statut : {profile.statut}</Text>
              {profile.is_verifed && <Text style={[styles.metaSmall, { color: '#047857' }]}>• Vérifié ✓</Text>}
            </View>
          </View>
        </View>

        <View style={styles.kvGrid}>
          <View style={styles.kvItem}>
            <Phone size={13} color="#64748B" />
            <Text style={styles.kvText}>{profile.telephone || 'Non renseigné'}</Text>
          </View>
          <View style={styles.kvItem}>
            <Mail size={13} color="#64748B" />
            <Text style={styles.kvText}>{profile.email || 'Non renseigné'}</Text>
          </View>
          {profile.zone && (
            <View style={styles.kvItem}>
              <MapPin size={13} color="#64748B" />
              <Text style={styles.kvText}>Zone : {profile.zone.nom}</Text>
            </View>
          )}
          {profile.created_at && (
            <View style={styles.kvItem}>
              <Calendar size={13} color="#64748B" />
              <Text style={styles.kvText}>
                Inscrit le {new Date(profile.created_at).toLocaleDateString('fr-FR')}
              </Text>
            </View>
          )}
        </View>

        <Text style={styles.metaSmall}>
          Activité : {profile.properties_count} bien(s) • {profile.visits_count} visite(s) •{' '}
          {profile.search_requests_count} recherche(s)
        </Text>
      </View>
    );
  };

  if (!target) return null;

  return (
    <Modal visible={Boolean(target)} transparent animationType="fade" onRequestClose={onClose}>
      <View style={styles.modalBackdrop}>
        <View style={styles.inspectCard}>
          <View style={styles.modalHeader}>
            <View style={{ flex: 1 }}>
              <Text style={styles.modalTitle}>
                {target.type === 'publication'
                  ? `Supervision Publication — ${pubData?.reference || `PUB-${target.id}`}`
                  : target.type === 'visite'
                  ? `Supervision Visite — ${visiteData?.reference || `VIS-${target.id}`}`
                  : `Supervision Recherche — ${demandeData?.reference || `REC-${target.id}`}`}
              </Text>
              <Text style={styles.modalSub}>
                Accès complet réservé aux Super Administrateurs
              </Text>
            </View>
            <Pressable onPress={onClose} style={styles.iconCircleBtn}>
              <X size={16} color="#0F172A" />
            </Pressable>
          </View>

          {loading ? (
            <View style={styles.centerPad}>
              <ActivityIndicator size="large" color="#008751" />
              <Text style={styles.mutedText}>Chargement de la fiche complète...</Text>
            </View>
          ) : errorMsg ? (
            <View style={styles.centerPad}>
              <Text style={[styles.emptyTitle, { color: '#DC2626' }]}>{errorMsg}</Text>
            </View>
          ) : (
            <ScrollView style={{ maxHeight: 540 }} contentContainerStyle={{ gap: 14 }}>
              {/* ===================== PUBLICATION ===================== */}
              {pubData && (
                <>
                  {renderUserProfileCard('Profil complet de l’auteur', pubData.author)}

                  <View style={styles.sectionBox}>
                    <View style={styles.sectionHeaderRow}>
                      <Building2 size={15} color="#008751" />
                      <Text style={styles.sectionHeading}>Informations complètes du bien</Text>
                      <View style={{ flex: 1 }} />
                      {(() => {
                        const st = getStatusDisplay(pubData.publication.status);
                        return (
                          <View style={[styles.statusBadge, { backgroundColor: st.bg }]}>
                            <Text style={{ color: st.text, fontSize: 11, fontWeight: '800' }}>
                              {st.label}
                            </Text>
                          </View>
                        );
                      })()}
                    </View>

                    <Text style={styles.bigTitle}>
                      {pubData.publication.type.toUpperCase()} —{' '}
                      {pubData.publication.transaction_type === 'vente' ? 'À vendre' : 'À louer'}
                    </Text>
                    <Text style={styles.bigPrice}>
                      {formatFcfa(pubData.publication.prix)}
                      {pubData.publication.transaction_type === 'location'
                        ? formatRentalPeriodSuffix(pubData.publication.rental_period)
                        : ''}
                      {pubData.publication.is_negotiable ? ' (Négociable)' : ''}
                    </Text>

                    <Text style={styles.detailLine}>
                      Localisation :{' '}
                      {[
                        pubData.publication.quartier,
                        pubData.publication.arrondissement
                          ? `Arr. ${pubData.publication.arrondissement}`
                          : null,
                        pubData.publication.commune,
                      ]
                        .filter(Boolean)
                        .join(', ')}
                    </Text>
                    {pubData.publication.location_details ? (
                      <Text style={styles.detailLine}>
                        Repères précis : {pubData.publication.location_details}
                      </Text>
                    ) : null}
                    <Text style={styles.detailLine}>
                      Caractéristiques :{' '}
                      {[
                        pubData.publication.surface ? `${pubData.publication.surface} m²` : null,
                        pubData.publication.nombres_chambres
                          ? `${pubData.publication.nombres_chambres} chambre(s)`
                          : null,
                        pubData.publication.avance_mois
                          ? `Avance : ${pubData.publication.avance_mois} mois`
                          : null,
                        pubData.publication.rental_duration_min
                          ? `Durée min. : ${pubData.publication.rental_duration_min} mois`
                          : null,
                        pubData.publication.parcelle_usage
                          ? `Usage : ${pubData.publication.parcelle_usage}`
                          : null,
                      ]
                        .filter(Boolean)
                        .join(' • ') || '—'}
                    </Text>
                    {pubData.publication.accessibilite ? (
                      <Text style={styles.detailLine}>
                        Accessibilité : {pubData.publication.accessibilite}
                      </Text>
                    ) : null}
                    {pubData.publication.eau_courant ? (
                      <Text style={styles.detailLine}>
                        Eau & Électricité : {pubData.publication.eau_courant}
                      </Text>
                    ) : null}
                    {pubData.publication.description ? (
                      <Text style={styles.detailLine}>
                        Description : {pubData.publication.description}
                      </Text>
                    ) : null}
                    {pubData.publication.motif_rejet ? (
                      <Text style={[styles.detailLine, { color: '#DC2626', fontWeight: '700' }]}>
                        Motif de rejet : {pubData.publication.motif_rejet}
                      </Text>
                    ) : null}

                    {/* Photos & Vidéos */}
                    {pubData.publication.media.length > 0 && (
                      <View style={{ gap: 6, marginTop: 6 }}>
                        <Text style={styles.subLabel}>
                          Médias ({pubData.publication.media.length})
                        </Text>
                        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }}>
                          {pubData.publication.media.map((m) => {
                            const url = m.resolved_url || resolveStorageUrl(m.media_url, storageBaseUrl);
                            if (!url) return null;
                            return m.media_type === 'video' ? (
                              <View key={m.id} style={styles.videoChip}>
                                <Text style={styles.videoChipText}>Vidéo #{m.id}</Text>
                              </View>
                            ) : (
                              <Image key={m.id} source={{ uri: url }} style={styles.thumbPhoto} contentFit="cover" />
                            );
                          })}
                        </ScrollView>
                      </View>
                    )}

                    {/* Documents administratifs */}
                    <View style={{ gap: 6, marginTop: 6 }}>
                      <Text style={styles.subLabel}>
                        Documents administratifs ({pubData.publication.documents.length})
                      </Text>
                      {pubData.publication.documents.length === 0 ? (
                        <Text style={styles.mutedText}>Aucun document joint.</Text>
                      ) : (
                        pubData.publication.documents.map((doc) => (
                          <View key={doc.id} style={styles.docRow}>
                            <FileText size={14} color="#008751" />
                            <Text style={{ flex: 1, fontSize: 12, fontWeight: '700', color: '#0F172A' }}>
                              {doc.document_label || doc.document_type || doc.nom || `Document #${doc.id}`}
                            </Text>
                            <Pressable
                              onPress={() =>
                                void propertyDocumentsApi.openSecureDocument(
                                  pubData.publication.id,
                                  doc.id,
                                  { inline: true, fileName: doc.original_name || doc.nom || 'doc' }
                                )
                              }
                              style={styles.secondarySmallBtn}>
                              <Eye size={12} color="#0F172A" />
                              <Text style={styles.secondarySmallBtnText}>Voir</Text>
                            </Pressable>
                            <Pressable
                              onPress={() =>
                                void propertyDocumentsApi.openSecureDocument(
                                  pubData.publication.id,
                                  doc.id,
                                  { inline: false, fileName: doc.original_name || doc.nom || 'doc' }
                                )
                              }
                              style={styles.secondarySmallBtn}>
                              <Download size={12} color="#0F172A" />
                            </Pressable>
                          </View>
                        ))
                      )}
                    </View>
                  </View>

                  {/* Décision Super Admin (distincte de la notification de supervision) */}
                  <View style={styles.sectionBox}>
                    <Text style={styles.sectionHeading}>Décision de modération Super Admin</Text>
                    <View style={{ flexDirection: 'row', gap: 10, flexWrap: 'wrap' }}>
                      {pubData.publication.status !== 'published' && (
                        <Pressable
                          disabled={busyAction}
                          onPress={() => void handleValidatePublication()}
                          style={[styles.primaryBtn, { flex: 1, opacity: busyAction ? 0.5 : 1 }]}>
                          <CheckCircle2 size={15} color="#FFFFFF" />
                          <Text style={styles.primaryBtnText}>Valider &amp; Publier</Text>
                        </Pressable>
                      )}
                      {pubData.publication.status !== 'rejected' && (
                        <Pressable
                          disabled={busyAction}
                          onPress={() => setRejectOpen((v) => !v)}
                          style={[styles.dangerBtn, { flex: 1 }]}>
                          <XCircle size={15} color="#DC2626" />
                          <Text style={styles.dangerBtnText}>Rejeter avec motif</Text>
                        </Pressable>
                      )}
                    </View>

                    {rejectOpen && (
                      <View style={{ gap: 8, marginTop: 8 }}>
                        <TextInput
                          style={styles.textInput}
                          multiline
                          placeholder="Indiquez le motif officiel du rejet (min. 5 caractères)..."
                          placeholderTextColor="#94A3B8"
                          value={rejectMotif}
                          onChangeText={setRejectMotif}
                        />
                        <Pressable
                          disabled={busyAction}
                          onPress={() => void handleRejectPublication()}
                          style={[styles.dangerSolidBtn, { opacity: busyAction ? 0.5 : 1 }]}>
                          <Text style={styles.primaryBtnText}>Confirmer le rejet</Text>
                        </Pressable>
                      </View>
                    )}
                  </View>

                  {pubData.history.length > 0 && (
                    <View style={styles.sectionBox}>
                      <View style={styles.sectionHeaderRow}>
                        <History size={14} color="#008751" />
                        <Text style={styles.sectionHeading}>Historique administratif</Text>
                      </View>
                      {pubData.history.map((h) => (
                        <Text key={h.id} style={styles.metaSmall}>
                          • {h.action} — {h.actor?.nom_complet || 'Système'} (
                          {h.created_at ? new Date(h.created_at).toLocaleString('fr-FR') : '—'})
                        </Text>
                      ))}
                    </View>
                  )}
                </>
              )}

              {/* ===================== VISITE PHYSIQUE ===================== */}
              {visiteData && (
                <>
                  {renderUserProfileCard('Profil complet du demandeur', visiteData.requester)}

                  <View style={styles.sectionBox}>
                    <View style={styles.sectionHeaderRow}>
                      <CalendarCheck size={15} color="#D97706" />
                      <Text style={styles.sectionHeading}>Détails de la demande de visite</Text>
                      <View style={{ flex: 1 }} />
                      {(() => {
                        const st = getStatusDisplay(visiteData.visite.status);
                        return (
                          <View style={[styles.statusBadge, { backgroundColor: st.bg }]}>
                            <Text style={{ color: st.text, fontSize: 11, fontWeight: '800' }}>
                              {st.label}
                            </Text>
                          </View>
                        );
                      })()}
                    </View>
                    <Text style={styles.detailLine}>
                      Date souhaitée :{' '}
                      {visiteData.visite.scheduled_date
                        ? new Date(visiteData.visite.scheduled_date).toLocaleString('fr-FR')
                        : '—'}
                    </Text>
                    <Text style={styles.detailLine}>
                      Zone affectée : {visiteData.visite.zone?.nom || 'Non assignée'}
                    </Text>
                    <Text style={styles.detailLine}>
                      Chef de zone responsable :{' '}
                      {visiteData.visite.chef_de_zone?.nom_complet || 'Non assigné'}
                    </Text>
                    {visiteData.visite.agent_assigne && (
                      <Text style={styles.detailLine}>
                        Agent secondaire : {visiteData.visite.agent_assigne.nom_complet}
                      </Text>
                    )}
                    {visiteData.visite.instructions_itineraire ? (
                      <Text style={styles.detailLine}>
                        Consignes : {visiteData.visite.instructions_itineraire}
                      </Text>
                    ) : null}
                    {visiteData.visite.compte_rendu ? (
                      <Text style={styles.detailLine}>
                        Compte-rendu : {visiteData.visite.compte_rendu}
                      </Text>
                    ) : null}

                    {visiteData.property && (
                      <View style={[styles.innerSubBox, { marginTop: 8 }]}>
                        <Text style={styles.subLabel}>
                          Bien concerné ({visiteData.property.reference})
                        </Text>
                        <Text style={styles.detailLine}>
                          {visiteData.property.type.toUpperCase()} ({visiteData.property.transaction_type}) —{' '}
                          {formatFcfa(visiteData.property.prix)}
                        </Text>
                        <Text style={styles.detailLine}>
                          {[visiteData.property.quartier, visiteData.property.commune]
                            .filter(Boolean)
                            .join(', ')}
                        </Text>
                      </View>
                    )}

                    {onJumpToSection && (
                      <Pressable
                        onPress={() => {
                          onClose();
                          onJumpToSection('visites', visiteData.visite.id);
                        }}
                        style={[styles.primaryBtn, { marginTop: 8 }]}>
                        <ShieldCheck size={15} color="#FFFFFF" />
                        <Text style={styles.primaryBtnText}>
                          Gérer / Affecter Zone &amp; Chef de zone
                        </Text>
                      </Pressable>
                    )}
                  </View>

                  {visiteData.requester_visits_history.length > 0 && (
                    <View style={styles.sectionBox}>
                      <Text style={styles.sectionHeading}>
                        Historique des demandes du client ({visiteData.requester_visits_history.length})
                      </Text>
                      {visiteData.requester_visits_history.map((item) => (
                        <Text key={item.id} style={styles.metaSmall}>
                          • {item.reference} — {item.property_summary} ({getStatusDisplay(item.status).label})
                        </Text>
                      ))}
                    </View>
                  )}

                  {visiteData.history.length > 0 && (
                    <View style={styles.sectionBox}>
                      <Text style={styles.sectionHeading}>Historique des affectations &amp; statuts</Text>
                      {visiteData.history.map((h) => (
                        <Text key={h.id} style={styles.metaSmall}>
                          • {h.action} — {h.actor?.nom_complet || 'Système'} (
                          {h.created_at ? new Date(h.created_at).toLocaleString('fr-FR') : '—'})
                        </Text>
                      ))}
                    </View>
                  )}
                </>
              )}

              {/* ===================== DEMANDE DE RECHERCHE ===================== */}
              {demandeData && (
                <>
                  {renderUserProfileCard('Profil complet du demandeur', demandeData.requester)}

                  <View style={styles.sectionBox}>
                    <View style={styles.sectionHeaderRow}>
                      <Search size={15} color="#4338CA" />
                      <Text style={styles.sectionHeading}>Critères complets de recherche</Text>
                    </View>
                    <Text style={styles.bigTitle}>
                      {demandeData.demande.property_type.toUpperCase()} —{' '}
                      {demandeData.demande.transaction_type === 'vente' ? 'Achat' : 'Location'}
                    </Text>
                    <Text style={styles.bigPrice}>
                      Budget max : {formatFcfa(demandeData.demande.budget_max)}
                    </Text>
                    <Text style={styles.detailLine}>
                      Localisation recherchée :{' '}
                      {[
                        demandeData.demande.target_quartier,
                        demandeData.demande.target_arrondissement,
                        demandeData.demande.target_commune,
                      ]
                        .filter(Boolean)
                        .join(', ')}
                    </Text>
                    <Text style={styles.detailLine}>
                      Statut : {demandeData.demande.workflow_status} ({demandeData.demande.status})
                    </Text>
                    {demandeData.demande.criteria_details ? (
                      <Text style={styles.detailLine}>
                        Précisions &amp; critères : {demandeData.demande.criteria_details}
                      </Text>
                    ) : null}
                    {demandeData.demande.gestionnaire && (
                      <Text style={styles.detailLine}>
                        Pris en charge par : {demandeData.demande.gestionnaire.nom_complet}
                      </Text>
                    )}

                    {onJumpToSection && (
                      <Pressable
                        onPress={() => {
                          onClose();
                          onJumpToSection('demandes', demandeData.demande.id);
                        }}
                        style={[styles.primaryBtn, { marginTop: 8, backgroundColor: '#4338CA' }]}>
                        <ExternalLink size={15} color="#FFFFFF" />
                        <Text style={styles.primaryBtnText}>Ouvrir dans Demandes &amp; Matching</Text>
                      </Pressable>
                    )}
                  </View>

                  {demandeData.history.length > 0 && (
                    <View style={styles.sectionBox}>
                      <Text style={styles.sectionHeading}>Historique du dossier</Text>
                      {demandeData.history.map((h) => (
                        <Text key={h.id} style={styles.metaSmall}>
                          • {h.action} — {h.actor?.nom_complet || 'Système'} (
                          {h.created_at ? new Date(h.created_at).toLocaleString('fr-FR') : '—'})
                        </Text>
                      ))}
                    </View>
                  )}
                </>
              )}
            </ScrollView>
          )}
        </View>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  bellBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    paddingHorizontal: 11,
    paddingVertical: 8,
    borderRadius: 11,
    borderWidth: 1,
    borderColor: '#E2E8F0',
    backgroundColor: '#FFFFFF',
  },
  bellBtnDark: {
    borderColor: 'rgba(255,255,255,0.2)',
    backgroundColor: 'rgba(255,255,255,0.1)',
  },
  bellBtnAlert: {
    borderColor: '#10B981',
    backgroundColor: '#ECFDF5',
  },
  bellText: { fontSize: 12, fontWeight: '700', color: '#0F172A' },
  bellBadge: {
    minWidth: 19,
    height: 19,
    borderRadius: 999,
    backgroundColor: '#DC2626',
    paddingHorizontal: 5,
    alignItems: 'center',
    justifyContent: 'center',
  },
  bellBadgeText: { color: '#FFFFFF', fontSize: 10, fontWeight: '900' },
  liveToastWrap: {
    position: 'absolute',
    top: 66,
    right: 16,
    zIndex: 999,
    maxWidth: 360,
    width: '90%',
  },
  liveToastCard: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: 10,
    padding: 12,
    borderRadius: 14,
    backgroundColor: '#0F172A',
    borderWidth: 1,
    borderColor: '#10B981',
    shadowColor: '#000',
    shadowOpacity: 0.25,
    shadowRadius: 12,
    elevation: 10,
  },
  liveToastDot: {
    width: 10,
    height: 10,
    borderRadius: 5,
    backgroundColor: '#10B981',
    marginTop: 4,
  },
  liveToastTitle: { color: '#FFFFFF', fontSize: 13, fontWeight: '800' },
  liveToastSub: { color: '#CBD5E1', fontSize: 12, lineHeight: 16 },
  modalBackdrop: {
    flex: 1,
    backgroundColor: 'rgba(15, 23, 42, 0.56)',
    justifyContent: 'center',
    alignItems: 'center',
    padding: 16,
  },
  notifDrawerCard: {
    width: '100%',
    maxWidth: 680,
    backgroundColor: '#FFFFFF',
    borderRadius: 18,
    padding: 18,
    gap: 12,
    maxHeight: '90%',
  },
  inspectCard: {
    width: '100%',
    maxWidth: 740,
    backgroundColor: '#FFFFFF',
    borderRadius: 18,
    padding: 18,
    gap: 12,
    maxHeight: '92%',
  },
  modalHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 10,
    borderBottomWidth: 1,
    borderBottomColor: '#E2E8F0',
    paddingBottom: 10,
  },
  modalTitle: { fontSize: 16, fontWeight: '900', color: '#0F172A' },
  modalSub: { fontSize: 12, color: '#64748B', fontWeight: '600' },
  iconCircleBtn: {
    width: 34,
    height: 34,
    borderRadius: 10,
    backgroundColor: '#F1F5F9',
    alignItems: 'center',
    justifyContent: 'center',
  },
  catRow: { gap: 8, paddingVertical: 2 },
  catPill: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    paddingHorizontal: 11,
    paddingVertical: 7,
    borderRadius: 999,
    borderWidth: 1,
  },
  catPillText: { fontSize: 12, fontWeight: '800' },
  catBadge: {
    minWidth: 18,
    height: 18,
    borderRadius: 999,
    paddingHorizontal: 5,
    alignItems: 'center',
    justifyContent: 'center',
  },
  catBadgeText: { color: '#FFFFFF', fontSize: 10, fontWeight: '900' },
  toolbarRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 8,
    flexWrap: 'wrap',
  },
  toggleChip: {
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 8,
    backgroundColor: '#F1F5F9',
  },
  toggleChipActive: { backgroundColor: '#0F172A' },
  toggleChipText: { fontSize: 11, fontWeight: '700', color: '#334155' },
  markAllBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 5,
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 8,
    backgroundColor: '#ECFDF5',
  },
  markAllText: { fontSize: 11, fontWeight: '800', color: '#047857' },
  centerPad: { alignItems: 'center', justifyContent: 'center', paddingVertical: 32, gap: 8 },
  emptyTitle: { fontSize: 14, fontWeight: '800', color: '#0F172A', textAlign: 'center' },
  mutedText: { fontSize: 12, color: '#64748B', textAlign: 'center' },
  notifItemCard: {
    borderWidth: 1.2,
    borderRadius: 14,
    padding: 12,
    gap: 6,
  },
  notifItemTop: { flexDirection: 'row', alignItems: 'center', gap: 6, flexWrap: 'wrap' },
  catTag: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    paddingHorizontal: 8,
    paddingVertical: 3,
    borderRadius: 999,
    borderWidth: 1,
  },
  catTagText: { fontSize: 10, fontWeight: '800' },
  refPill: {
    fontSize: 11,
    fontWeight: '900',
    color: '#0F172A',
    backgroundColor: '#E2E8F0',
    paddingHorizontal: 7,
    paddingVertical: 2,
    borderRadius: 6,
  },
  unreadPill: {
    backgroundColor: '#DC2626',
    paddingHorizontal: 7,
    paddingVertical: 2,
    borderRadius: 999,
  },
  unreadPillText: { color: '#FFFFFF', fontSize: 10, fontWeight: '800' },
  readTag: { fontSize: 10, fontWeight: '700', color: '#94A3B8' },
  notifTitle: { fontSize: 14, fontWeight: '900', color: '#0F172A' },
  notifBody: { fontSize: 12, lineHeight: 18, color: '#334155' },
  notifFooter: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 8,
    flexWrap: 'wrap',
    marginTop: 4,
  },
  notifDate: { fontSize: 11, color: '#64748B' },
  primarySmallBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 5,
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 8,
  },
  primarySmallBtnText: { color: '#FFFFFF', fontSize: 11, fontWeight: '800' },
  secondarySmallBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    paddingHorizontal: 9,
    paddingVertical: 6,
    borderRadius: 8,
    backgroundColor: '#F1F5F9',
  },
  secondarySmallBtnText: { color: '#0F172A', fontSize: 11, fontWeight: '700' },
  sectionBox: {
    borderWidth: 1,
    borderColor: '#E2E8F0',
    borderRadius: 14,
    padding: 13,
    gap: 8,
    backgroundColor: '#FFFFFF',
  },
  sectionHeaderRow: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  sectionHeading: { fontSize: 13, fontWeight: '900', color: '#0F172A' },
  profileRow: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  profileAvatar: { width: 44, height: 44, borderRadius: 22, backgroundColor: '#E2E8F0' },
  profileAvatarFallback: {
    width: 44,
    height: 44,
    borderRadius: 22,
    backgroundColor: '#008751',
    alignItems: 'center',
    justifyContent: 'center',
  },
  profileAvatarText: { color: '#FFFFFF', fontSize: 14, fontWeight: '900' },
  profileName: { fontSize: 15, fontWeight: '900', color: '#0F172A' },
  roleBadge: {
    backgroundColor: '#ECFDF5',
    borderColor: '#A7F3D0',
    borderWidth: 1,
    paddingHorizontal: 7,
    paddingVertical: 2,
    borderRadius: 999,
  },
  roleBadgeText: { fontSize: 10, fontWeight: '800', color: '#047857' },
  kvGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
  kvItem: { flexDirection: 'row', alignItems: 'center', gap: 5 },
  kvText: { fontSize: 12, fontWeight: '600', color: '#334155' },
  metaSmall: { fontSize: 11, color: '#64748B', fontWeight: '600' },
  statusBadge: { paddingHorizontal: 8, paddingVertical: 3, borderRadius: 999 },
  bigTitle: { fontSize: 15, fontWeight: '900', color: '#0F172A' },
  bigPrice: { fontSize: 17, fontWeight: '900', color: '#008751' },
  detailLine: { fontSize: 13, lineHeight: 19, color: '#334155' },
  subLabel: { fontSize: 12, fontWeight: '800', color: '#0F172A' },
  thumbPhoto: { width: 112, height: 82, borderRadius: 10, backgroundColor: '#E2E8F0' },
  videoChip: {
    width: 112,
    height: 82,
    borderRadius: 10,
    backgroundColor: '#0F172A',
    alignItems: 'center',
    justifyContent: 'center',
  },
  videoChipText: { color: '#FFFFFF', fontSize: 12, fontWeight: '800' },
  docRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    padding: 8,
    borderRadius: 10,
    backgroundColor: '#F8FAFC',
    borderWidth: 1,
    borderColor: '#E2E8F0',
  },
  innerSubBox: {
    padding: 10,
    borderRadius: 10,
    backgroundColor: '#F8FAFC',
    borderWidth: 1,
    borderColor: '#E2E8F0',
    gap: 4,
  },
  primaryBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
    backgroundColor: '#008751',
    borderRadius: 11,
    paddingVertical: 11,
    paddingHorizontal: 14,
  },
  primaryBtnText: { color: '#FFFFFF', fontSize: 13, fontWeight: '800' },
  dangerBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
    backgroundColor: '#FEF2F2',
    borderWidth: 1,
    borderColor: '#FECACA',
    borderRadius: 11,
    paddingVertical: 11,
    paddingHorizontal: 14,
  },
  dangerBtnText: { color: '#DC2626', fontSize: 13, fontWeight: '800' },
  dangerSolidBtn: {
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: '#DC2626',
    borderRadius: 11,
    paddingVertical: 11,
    paddingHorizontal: 14,
  },
  textInput: {
    borderWidth: 1,
    borderColor: '#CBD5E1',
    borderRadius: 10,
    padding: 10,
    minHeight: 72,
    fontSize: 13,
    color: '#0F172A',
    textAlignVertical: 'top',
  },
});
