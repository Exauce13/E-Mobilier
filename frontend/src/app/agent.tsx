import { router } from 'expo-router';
import React, { useEffect } from 'react';
import { ActivityIndicator, View } from 'react-native';

import { AgentWorkspace } from '@/components/agent/agent-workspace';
import { useAuth } from '@/context/auth-context';
import { useTheme } from '@/hooks/use-theme';

export default function AgentDashboardScreen() {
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
      <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: theme.background }}>
        <ActivityIndicator size="large" color={theme.primary} />
      </View>
    );
  }

  return <AgentWorkspace embeddedInTabs={false} />;
}
