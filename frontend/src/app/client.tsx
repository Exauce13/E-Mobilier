import { router, useLocalSearchParams } from 'expo-router';
import React, { useEffect } from 'react';
import { ActivityIndicator, View } from 'react-native';

import {
  ClientWorkspace,
  type ClientWorkspaceSection,
} from '@/components/client/client-workspace';
import { useAuth } from '@/context/auth-context';
import { useTheme } from '@/hooks/use-theme';

export default function ClientSpaceScreen() {
  const theme = useTheme();
  const { isAuthenticated, isLoading, isSuperAdmin } = useAuth();
  const params = useLocalSearchParams<{ tab?: string }>();
  const rawTab = Array.isArray(params.tab) ? params.tab[0] : params.tab;
  const initialSection: ClientWorkspaceSection =
    rawTab === 'recherches' || rawTab === 'visites' || rawTab === 'profil' || rawTab === 'annonces'
      ? rawTab
      : 'annonces';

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
      <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: theme.background }}>
        <ActivityIndicator size="large" color={theme.primary} />
      </View>
    );
  }

  return <ClientWorkspace embeddedInTabs={false} initialSection={initialSection} />;
}
