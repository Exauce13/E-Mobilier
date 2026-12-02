import { router } from 'expo-router';
import React, { useEffect } from 'react';
import { ActivityIndicator, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { RegisterView } from '@/components/auth/register-view';
import { useAuth } from '@/context/auth-context';
import { useTheme } from '@/hooks/use-theme';

export default function RegisterScreen() {
  const theme = useTheme();
  const { isAuthenticated, isLoading, isSuperAdmin, getDashboardRoute } = useAuth();

  useEffect(() => {
    if (!isLoading && isAuthenticated) {
      router.replace((isSuperAdmin ? '/super-admin/dashboard' : getDashboardRoute()) as any);
    }
  }, [isLoading, isAuthenticated, isSuperAdmin, getDashboardRoute]);

  if (isLoading || isAuthenticated) {
    return (
      <SafeAreaView
        edges={['top', 'bottom']}
        style={[styles.container, styles.centered, { backgroundColor: theme.background }]}>
        <ActivityIndicator size="large" color={theme.primary} />
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView edges={['top', 'bottom']} style={[styles.container, { backgroundColor: theme.background }]}>
      <View style={styles.content}>
        <RegisterView
          onNavigateToLogin={() => router.push('/login' as any)}
          onBack={() => {
            if (router.canGoBack()) {
              router.back();
            } else {
              router.replace('/' as any);
            }
          }}
          onSuccessRegister={(userData) => {
            const target = userData.role === 'agent_immobilier' ? '/agent' : '/client';
            router.replace(target as any);
          }}
        />
      </View>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
  },
  centered: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  content: {
    flex: 1,
  },
});
