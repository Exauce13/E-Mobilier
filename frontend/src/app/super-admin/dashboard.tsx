import { router, useLocalSearchParams } from 'expo-router';
import { LogOut, ShieldAlert, ShieldCheck } from 'lucide-react-native';
import React, { useEffect, useState } from 'react';
import {
  ActivityIndicator,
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
import { SuperAdminPrincipalPortal } from '@/components/super-admin/super-admin-portal';
import {
  SuperAdminPostsSection,
  SuperAdminSettingsSection,
} from '@/components/super-admin/super-admin-sections';
import {
  SuperAdminInspectionModal,
  SuperAdminNotificationBell,
  type SupervisionInspectionTarget,
} from '@/components/super-admin/super-admin-supervision-center';
import { Spacing } from '@/constants/theme';
import { useAuth } from '@/context/auth-context';
import { useResponsive } from '@/hooks/use-responsive';
import { useTheme } from '@/hooks/use-theme';

type TechTabKey =
  | 'metrics'
  | 'publish'
  | 'moderation'
  | 'catalogue'
  | 'visites'
  | 'demandes'
  | 'kyc'
  | 'governance'
  | 'parametres'
  | 'tech';

const TECH_TABS: { key: TechTabKey; label: string }[] = [
  { key: 'metrics', label: 'Vue globale' },
  { key: 'publish', label: '+ Publier un bien' },
  { key: 'catalogue', label: 'Tous les posts' },
  { key: 'moderation', label: 'Modération' },
  { key: 'visites', label: 'Visites' },
  { key: 'demandes', label: 'Demandes' },
  { key: 'kyc', label: 'Agents KYC' },
  { key: 'governance', label: 'Gouvernance' },
  { key: 'parametres', label: 'Paramètres' },
  { key: 'tech', label: 'Tech & Sécurité' },
];

export default function SuperAdminDashboardScreen() {
  const {
    user,
    isAuthenticated,
    isLoading,
    isSuperAdmin,
    isSuperAdminPrincipal,
    getDashboardRoute,
  } = useAuth();

  // Utilisateur non authentifié -> redirection immédiate vers /super-admin/login
  useEffect(() => {
    if (!isLoading && !isAuthenticated) {
      router.replace('/super-admin/login' as any);
    }
  }, [isLoading, isAuthenticated]);

  if (isLoading || !isAuthenticated) {
    return (
      <SafeAreaView style={styles.loadingScreen}>
        <ActivityIndicator size="large" color="#10B981" />
        <Text style={styles.loadingText}>Chargement de l’espace Super Administrateur...</Text>
      </SafeAreaView>
    );
  }

  // Utilisateur authentifié mais non Super Admin -> accès refusé strict
  if (!isSuperAdmin) {
    const targetRoute = getDashboardRoute();
    return (
      <SafeAreaView style={styles.deniedScreen}>
        <View style={styles.deniedCard}>
          <View style={styles.deniedIconBox}>
            <ShieldAlert size={30} color="#F87171" strokeWidth={2.2} />
          </View>
          <Text style={styles.deniedTitle}>Accès refusé</Text>
          <Text style={styles.deniedSub}>
            Le tableau de bord Super Administrateur est strictement réservé aux comptes Super Admin.
            Votre rôle actuel ({user?.primary_role || user?.roles?.[0] || 'Utilisateur'}) ne dispose
            pas des droits requis.
          </Text>
          <Pressable
            onPress={() => router.replace(targetRoute as any)}
            style={styles.returnBtn}>
            <Text style={styles.returnBtnText}>Accéder à mon espace</Text>
          </Pressable>
        </View>
      </SafeAreaView>
    );
  }

  if (isSuperAdminPrincipal) {
    return <SuperAdminPrincipalPortal initialPage="dashboard" />;
  }

  return <SuperAdminTechniqueDashboard />;
}

function SuperAdminTechniqueDashboard() {
  const params = useLocalSearchParams<{
    section?: string;
    inspectType?: string;
    inspectId?: string;
  }>();
  const theme = useTheme();
  const insets = useSafeAreaInsets();
  const { contentMaxWidth, horizontalPadding } = useResponsive();
  const { user, logout } = useAuth();
  const [activeTab, setActiveTab] = useState<TechTabKey>(
    params.section === 'moderation'
      ? 'catalogue'
      : params.section === 'visites'
      ? 'visites'
      : 'metrics'
  );
  const [focusVisiteId, setFocusVisiteId] = useState<number | null>(null);
  const [postsRefreshKey, setPostsRefreshKey] = useState(0);
  const [inspectTarget, setInspectTarget] = useState<SupervisionInspectionTarget | null>(() => {
    const idNum = Number(params.inspectId);
    if (
      (params.inspectType === 'publication' ||
        params.inspectType === 'visite' ||
        params.inspectType === 'demande') &&
      Number.isInteger(idNum) &&
      idNum > 0
    ) {
      return { type: params.inspectType, id: idNum };
    }
    return null;
  });
  const noopCharte = () => {};

  return (
    <SafeAreaView edges={['top']} style={[styles.techRoot, { backgroundColor: theme.background }]}>
      {/* Executive Dark Topbar */}
      <View style={styles.techHeader}>
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 10, flex: 1 }}>
          <View style={styles.techLogo}>
            <ShieldCheck size={20} color="#10B981" strokeWidth={2.3} />
          </View>
          <View style={{ flex: 1 }}>
            <Text numberOfLines={1} style={styles.techHeaderTitle}>
              Super Admin Technique
            </Text>
            <Text numberOfLines={1} style={styles.techHeaderSub}>
              {user?.name || 'Super Administrateur'} • Gouvernance &amp; Supervision
            </Text>
          </View>
        </View>

        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
          <SuperAdminNotificationBell
            darkVariant
            refreshTrigger={postsRefreshKey}
            onInspect={(target) => setInspectTarget(target)}
            onNavigateSection={(section) => {
              if (section === 'equipe') setActiveTab('kyc');
              else if (section === 'demasquages') setActiveTab('tech');
              else if (section === 'visites') setActiveTab('visites');
              else setActiveTab('catalogue');
            }}
          />
          <Pressable
            onPress={() => router.push('/my-properties' as any)}
            style={styles.headerActionBtn}>
            <Text style={styles.headerActionText}>Mes annonces</Text>
          </Pressable>
          <Pressable onPress={() => void logout()} style={styles.logoutBtn}>
            <LogOut size={15} color="#FCA5A5" strokeWidth={2.2} />
            <Text style={styles.logoutBtnText}>Déconnexion</Text>
          </Pressable>
        </View>
      </View>

      {/* Navigation Tabs */}
      <View style={[styles.tabBar, { backgroundColor: theme.cardBackground, borderBottomColor: theme.cardBorder }]}>
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.tabScroll}>
          {TECH_TABS.map((tab) => {
            const active = activeTab === tab.key;
            return (
              <Pressable
                key={tab.key}
                onPress={() => setActiveTab(tab.key)}
                style={[
                  styles.tabPill,
                  { backgroundColor: active ? '#0F172A' : theme.backgroundElement },
                ]}>
                <Text style={{ color: active ? '#10B981' : theme.text, fontWeight: '800', fontSize: 13 }}>
                  {tab.label}
                </Text>
              </Pressable>
            );
          })}
        </ScrollView>
      </View>

      <ScrollView
        contentContainerStyle={[
          styles.scrollBody,
          {
            maxWidth: contentMaxWidth,
            paddingHorizontal: horizontalPadding,
            paddingBottom: insets.bottom + 32,
          },
        ]}>
        {activeTab === 'metrics' && <MetricsSection onCharteRequired={noopCharte} />}
        {activeTab === 'publish' && <PublishPropertyForm mode="admin" bottomPadding={32} />}
        {activeTab === 'catalogue' && (
          <SuperAdminPostsSection
            key={`tech-posts-${postsRefreshKey}`}
            onOpenPublish={() => setActiveTab('publish')}
            onInspectPublication={(id) => setInspectTarget({ type: 'publication', id })}
          />
        )}
        {activeTab === 'moderation' && <ModerationSection onCharteRequired={noopCharte} />}
        {activeTab === 'visites' && (
          <VisitesOpsSection
            key={`tech-vis-${focusVisiteId ?? 'all'}`}
            initialVisiteId={focusVisiteId}
            onCharteRequired={noopCharte}
          />
        )}
        {activeTab === 'demandes' && <DemandesMatchingSection onCharteRequired={noopCharte} />}
        {activeTab === 'kyc' && <AgentsKycSection onCharteRequired={noopCharte} />}
        {activeTab === 'governance' && <GovernanceSection />}
        {activeTab === 'parametres' && <SuperAdminSettingsSection />}
        {activeTab === 'tech' && (
          <View style={{ gap: 16 }}>
            <TechHealthSection />
            <DemasquagesSection onCharteRequired={noopCharte} />
          </View>
        )}
      </ScrollView>

      <SuperAdminInspectionModal
        target={inspectTarget}
        onClose={() => setInspectTarget(null)}
        onJumpToSection={(section, entityId) => {
          if (section === 'visites') {
            setFocusVisiteId(entityId);
            setActiveTab('visites');
          } else if (section === 'demandes') {
            setActiveTab('demandes');
          } else {
            setActiveTab('catalogue');
          }
        }}
        onModerationChanged={() => setPostsRefreshKey((k) => k + 1)}
      />
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  loadingScreen: {
    flex: 1,
    backgroundColor: '#090F1D',
    justifyContent: 'center',
    alignItems: 'center',
    gap: 14,
  },
  loadingText: {
    color: '#94A3B8',
    fontSize: 14,
    fontWeight: '600',
  },
  deniedScreen: {
    flex: 1,
    backgroundColor: '#090F1D',
    justifyContent: 'center',
    alignItems: 'center',
    padding: 24,
  },
  deniedCard: {
    width: '100%',
    maxWidth: 440,
    backgroundColor: '#111A2E',
    borderColor: 'rgba(239, 68, 68, 0.45)',
    borderWidth: 1,
    borderRadius: 20,
    padding: 28,
    alignItems: 'center',
    gap: 12,
  },
  deniedIconBox: {
    width: 60,
    height: 60,
    borderRadius: 18,
    backgroundColor: 'rgba(239, 68, 68, 0.14)',
    alignItems: 'center',
    justifyContent: 'center',
  },
  deniedTitle: {
    color: '#F8FAFC',
    fontSize: 20,
    fontWeight: '900',
  },
  deniedSub: {
    color: '#94A3B8',
    fontSize: 13,
    lineHeight: 20,
    textAlign: 'center',
  },
  returnBtn: {
    marginTop: 8,
    backgroundColor: '#10B981',
    paddingHorizontal: 22,
    paddingVertical: 13,
    borderRadius: 12,
  },
  returnBtnText: {
    color: '#052E16',
    fontSize: 14,
    fontWeight: '900',
  },
  techRoot: {
    flex: 1,
  },
  techHeader: {
    backgroundColor: '#0B1120',
    paddingHorizontal: 16,
    paddingVertical: 14,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 10,
    borderBottomWidth: 1,
    borderBottomColor: '#1E2D4A',
  },
  techLogo: {
    width: 38,
    height: 38,
    borderRadius: 11,
    backgroundColor: 'rgba(16, 185, 129, 0.14)',
    borderWidth: 1,
    borderColor: 'rgba(16, 185, 129, 0.35)',
    alignItems: 'center',
    justifyContent: 'center',
  },
  techHeaderTitle: {
    color: '#F8FAFC',
    fontSize: 16,
    fontWeight: '900',
  },
  techHeaderSub: {
    color: '#94A3B8',
    fontSize: 12,
  },
  headerActionBtn: {
    backgroundColor: '#1E293B',
    paddingHorizontal: 12,
    paddingVertical: 8,
    borderRadius: 10,
  },
  headerActionText: {
    color: '#E2E8F0',
    fontSize: 12,
    fontWeight: '700',
  },
  logoutBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    backgroundColor: 'rgba(239, 68, 68, 0.15)',
    borderWidth: 1,
    borderColor: 'rgba(239, 68, 68, 0.35)',
    paddingHorizontal: 12,
    paddingVertical: 8,
    borderRadius: 10,
  },
  logoutBtnText: {
    color: '#FCA5A5',
    fontSize: 12,
    fontWeight: '800',
  },
  tabBar: {
    borderBottomWidth: 1,
    paddingVertical: 8,
  },
  tabScroll: {
    paddingHorizontal: Spacing.three,
    gap: 8,
  },
  tabPill: {
    paddingHorizontal: 14,
    paddingVertical: 8,
    borderRadius: 14,
  },
  scrollBody: {
    padding: Spacing.three,
    width: '100%',
    alignSelf: 'center',
  },
});
