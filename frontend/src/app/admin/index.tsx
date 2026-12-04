import { router, useLocalSearchParams } from 'expo-router';
import { Bell } from 'lucide-react-native';
import React, { useEffect, useMemo, useState } from 'react';
import {
  ActivityIndicator,
  Modal,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import { SafeAreaView, useSafeAreaInsets } from 'react-native-safe-area-context';

import {
  AgentsKycSection,
  DemasquagesSection,
  GovernanceSection,
  TechHealthSection,
} from '@/components/admin/admin-gov-sections';
import {
  DemandesMatchingSection,
  MetricsSection,
  ModerationSection,
  VisitesOpsSection,
} from '@/components/admin/admin-ops-sections';
import { PublishPropertyForm } from '@/components/publish/publish-property-form';
import {
  SuperAdminPostsSection,
  SuperAdminSettingsSection,
} from '@/components/super-admin/super-admin-sections';
import { ScreenHeader } from '@/components/ui/screen-header';
import { Spacing } from '@/constants/theme';
import { useAuth } from '@/context/auth-context';
import { useResponsive } from '@/hooks/use-responsive';
import { useTheme } from '@/hooks/use-theme';
import { cguApi } from '@/services/api';
import { showMessage } from '@/utils/dialog';

type AdminTabKey =
  | 'metrics'
  | 'publish'
  | 'moderation'
  | 'catalogue'
  | 'visites'
  | 'demandes'
  | 'demasquages'
  | 'kyc'
  | 'governance'
  | 'parametres'
  | 'tech';

export default function AdminDashboardScreen() {
  const theme = useTheme();
  const { isAuthenticated, isLoading, isSuperAdmin } = useAuth();

  useEffect(() => {
    if (isLoading) return;
    if (!isAuthenticated) {
      router.replace('/login' as any);
      return;
    }
    if (isSuperAdmin) {
      router.replace('/super-admin/dashboard' as any);
    }
  }, [isLoading, isAuthenticated, isSuperAdmin]);

  if (isLoading || !isAuthenticated || isSuperAdmin) {
    return (
      <SafeAreaView style={[styles.container, styles.deniedBox, { backgroundColor: theme.background }]}>
        <ActivityIndicator size="large" color={theme.primary} />
      </SafeAreaView>
    );
  }

  return <StandardAdminDashboard />;
}

function StandardAdminDashboard() {
  const { tab: tabParam, visiteId: visiteIdParam } = useLocalSearchParams<{
    tab?: string;
    visiteId?: string;
  }>();
  const theme = useTheme();
  const insets = useSafeAreaInsets();
  const { contentMaxWidth, horizontalPadding } = useResponsive();
  const { isAdminStaff, isSuperAdmin, hasAnyRole, unreadNotificationsCount, refreshUnreadCount } = useAuth();

  const initialVisiteId = useMemo(() => {
    const parsed = Number(visiteIdParam);
    return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
  }, [visiteIdParam]);

  const tabs = useMemo(() => {
    const canKyc = hasAnyRole(['Super Admin Principal', 'Super Admin Technique', 'Secrétaire', 'Admin']);
    const list: Array<{ key: AdminTabKey; label: string }> = [
      { key: 'metrics', label: 'Métriques' },
      { key: 'publish', label: '+ Publier un bien' },
      { key: 'moderation', label: 'Modération' },
      { key: 'visites', label: 'Visites' },
      { key: 'demandes', label: 'Demandes' },
      { key: 'demasquages', label: 'Démasquages' },
    ];
    if (canKyc) list.push({ key: 'kyc', label: 'Agents KYC' });
    if (isSuperAdmin) {
      list.push({ key: 'catalogue', label: 'Tous les posts' });
      list.push({ key: 'governance', label: 'Gouvernance' });
      list.push({ key: 'parametres', label: 'Paramètres' });
      list.push({ key: 'tech', label: 'Tech & Sécurité' });
    }
    return list;
  }, [hasAnyRole, isSuperAdmin]);

  const resolvedInitialTab: AdminTabKey =
    tabParam === 'visites' ||
    tabParam === 'demandes' ||
    tabParam === 'moderation' ||
    tabParam === 'demasquages' ||
    tabParam === 'metrics'
      ? (tabParam as AdminTabKey)
      : initialVisiteId
      ? 'visites'
      : 'metrics';

  const [activeTab, setActiveTab] = useState<AdminTabKey>(resolvedInitialTab);
  const [charteModalVisible, setCharteModalVisible] = useState(false);
  const [charteMsg, setCharteMsg] = useState<string | null>(null);
  const [signing, setSigning] = useState(false);
  const [refreshTick, setRefreshTick] = useState(0);

  const handleCharteRequired = (msg?: string) => {
    setCharteMsg(
      msg ||
        "La signature de la Charte de Confidentialité et de Non-Contournement est requise pour accéder aux opérations."
    );
    setCharteModalVisible(true);
  };

  const handleSignCharte = async () => {
    setSigning(true);
    const res = await cguApi.signerCharte(true);
    setSigning(false);
    if (res.success) {
      setCharteModalVisible(false);
      setRefreshTick((t) => t + 1);
      showMessage('Charte signée', res.message || 'Accès administration débloqué.');
    } else {
      showMessage('Erreur', res.message || 'Impossible de signer la charte.');
    }
  };

  if (!isAdminStaff) {
    return (
      <SafeAreaView style={[styles.container, { backgroundColor: theme.background }]}>
        <ScreenHeader title="Administration" />
        <View style={styles.deniedBox}>
          <Text style={[styles.deniedTitle, { color: theme.text }]}>Accès restreint</Text>
          <Text style={{ color: theme.textSecondary, textAlign: 'center' }}>
            Cet espace est réservé aux profils d'administration E-Mobilier.
          </Text>
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView edges={['top']} style={[styles.container, { backgroundColor: theme.background }]}>
      <ScreenHeader
        title="Administration E-Mobilier"
        subtitle="Gouvernance, Modération & Opérations"
        rightAction={
          <View style={{ flexDirection: 'row', gap: 6, alignItems: 'center' }}>
            <Pressable
              accessibilityLabel="Mes notifications"
              onPress={() => {
                void refreshUnreadCount();
                router.push('/notifications' as any);
              }}
              style={[
                styles.charteBtn,
                {
                  backgroundColor: theme.backgroundElement,
                  flexDirection: 'row',
                  alignItems: 'center',
                  gap: 5,
                },
              ]}>
              <Bell size={14} color={theme.text} strokeWidth={2.2} />
              <Text style={[styles.charteBtnText, { color: theme.text }]}>Notifs</Text>
              {unreadNotificationsCount > 0 ? (
                <View style={styles.notifBadge}>
                  <Text style={styles.notifBadgeText}>
                    {unreadNotificationsCount > 99 ? '99+' : unreadNotificationsCount}
                  </Text>
                </View>
              ) : null}
            </Pressable>
            <Pressable
              onPress={() => router.push('/my-properties' as any)}
              style={[styles.charteBtn, { backgroundColor: theme.primaryLight }]}>
              <Text style={[styles.charteBtnText, { color: theme.primaryDark }]}>Mes annonces</Text>
            </Pressable>
            {!isSuperAdmin ? (
              <Pressable
                onPress={() => setCharteModalVisible(true)}
                style={[styles.charteBtn, { backgroundColor: theme.gold }]}>
                <Text style={styles.charteBtnText}>Charte</Text>
              </Pressable>
            ) : null}
          </View>
        }
      />

      {/* Horizontal Tab Bar */}
      <View style={[styles.tabBarWrap, { borderBottomColor: theme.cardBorder, backgroundColor: theme.cardBackground }]}>
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.tabScroll}>
          {tabs.map((tab) => {
            const active = activeTab === tab.key;
            return (
              <Pressable
                key={tab.key}
                onPress={() => setActiveTab(tab.key)}
                style={[
                  styles.tabPill,
                  { backgroundColor: active ? theme.primary : theme.backgroundElement },
                ]}>
                <Text style={{ color: active ? '#FFFFFF' : theme.text, fontWeight: '700', fontSize: 13 }}>
                  {tab.label}
                </Text>
              </Pressable>
            );
          })}
        </ScrollView>
      </View>

      <ScrollView
        key={`${activeTab}-${refreshTick}`}
        contentContainerStyle={[
          styles.scroll,
          {
            maxWidth: contentMaxWidth,
            paddingHorizontal: horizontalPadding,
            paddingBottom: insets.bottom + 28,
          },
        ]}>
        {activeTab === 'metrics' && <MetricsSection onCharteRequired={handleCharteRequired} />}
        {activeTab === 'publish' && <PublishPropertyForm mode="admin" bottomPadding={32} />}
        {activeTab === 'moderation' && <ModerationSection onCharteRequired={handleCharteRequired} />}
        {activeTab === 'catalogue' && (
          <SuperAdminPostsSection onOpenPublish={() => setActiveTab('publish')} />
        )}
        {activeTab === 'visites' && (
          <VisitesOpsSection
            onCharteRequired={handleCharteRequired}
            initialVisiteId={initialVisiteId}
          />
        )}
        {activeTab === 'demandes' && <DemandesMatchingSection onCharteRequired={handleCharteRequired} />}
        {activeTab === 'demasquages' && <DemasquagesSection onCharteRequired={handleCharteRequired} />}
        {activeTab === 'kyc' && <AgentsKycSection onCharteRequired={handleCharteRequired} />}
        {activeTab === 'governance' && <GovernanceSection />}
        {activeTab === 'parametres' && <SuperAdminSettingsSection />}
        {activeTab === 'tech' && <TechHealthSection />}
      </ScrollView>

      {/* Charte de Non-Contournement Modal */}
      <Modal
        visible={charteModalVisible}
        transparent
        animationType="fade"
        onRequestClose={() => setCharteModalVisible(false)}>
        <View style={styles.modalBackdrop}>
          <View style={[styles.modalCard, { backgroundColor: theme.cardBackground, borderColor: theme.cardBorder }]}>
            <Text style={[styles.modalTitle, { color: theme.text }]}>
              Charte de Non-Contournement
            </Text>
            <Text style={{ color: theme.textSecondary, fontSize: 13, lineHeight: 19 }}>
              {charteMsg ||
                "En signant cette charte horodatée, vous vous engagez à respecter la confidentialité des coordonnées clients et les règles d'audit anti-contournement d'E-Mobilier."}
            </Text>
            <Pressable
              onPress={handleSignCharte}
              disabled={signing}
              style={[styles.signBtn, { backgroundColor: theme.primary }]}>
              <Text style={styles.signBtnText}>
                {signing ? 'Signature en cours...' : 'Accepter et signer numériquement'}
              </Text>
            </Pressable>
            <Pressable onPress={() => setCharteModalVisible(false)} style={styles.cancelLink}>
              <Text style={{ color: theme.textSecondary }}>Fermer</Text>
            </Pressable>
          </View>
        </View>
      </Modal>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1 },
  tabBarWrap: { borderBottomWidth: 1, paddingVertical: 8 },
  tabScroll: { paddingHorizontal: Spacing.three, gap: 8 },
  tabPill: { paddingHorizontal: 14, paddingVertical: 8, borderRadius: 16 },
  scroll: {
    padding: Spacing.three,
    maxWidth: 1000,
    width: '100%',
    alignSelf: 'center',
  },
  charteBtn: { paddingHorizontal: 10, paddingVertical: 6, borderRadius: 8 },
  charteBtnText: { color: '#0F172A', fontWeight: '800', fontSize: 12 },
  notifBadge: {
    minWidth: 18,
    height: 18,
    borderRadius: 9,
    paddingHorizontal: 5,
    backgroundColor: '#EF4444',
    alignItems: 'center',
    justifyContent: 'center',
  },
  notifBadgeText: { fontSize: 10, fontWeight: '800', color: '#FFFFFF' },
  deniedBox: { flex: 1, justifyContent: 'center', alignItems: 'center', padding: Spacing.five, gap: 8 },
  deniedTitle: { fontSize: 18, fontWeight: '800' },
  modalBackdrop: { flex: 1, backgroundColor: 'rgba(15,23,42,0.7)', justifyContent: 'center', alignItems: 'center', padding: Spacing.four },
  modalCard: { width: '100%', maxWidth: 520, borderRadius: 20, borderWidth: 1, padding: Spacing.four, gap: 12 },
  modalTitle: { fontSize: 18, fontWeight: '900' },
  signBtn: { borderRadius: 12, paddingVertical: 14, alignItems: 'center' },
  signBtnText: { color: '#FFFFFF', fontWeight: '800', fontSize: 14 },
  cancelLink: { alignItems: 'center', paddingVertical: 6 },
});
