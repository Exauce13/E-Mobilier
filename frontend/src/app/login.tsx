import { router } from 'expo-router';
import React, { useEffect } from 'react';
import { ActivityIndicator, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { LoginView } from '@/components/auth/login-view';
import { useAuth } from '@/context/auth-context';
import { useTheme } from '@/hooks/use-theme';

export default function LoginScreen() {
  const theme = useTheme();
  const { isAuthenticated, isLoading, isSuperAdmin, getDashboardRoute } = useAuth();

  // Si un utilisateur est déjà connecté :
  // - Super Admin -> redirection immédiate vers /super-admin/dashboard
  // - Autre rôle -> redirection vers son espace dédié (/admin, /agent ou /client)
  useEffect(() => {
    if (!isLoading && isAuthenticated) {
      const target = isSuperAdmin ? '/super-admin/dashboard' : getDashboardRoute();
      router.replace(target as any);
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
        <LoginView
          onNavigateToRegister={() => router.push('/register' as any)}
          onBack={() => {
            if (router.canGoBack()) {
              router.back();
            } else {
              router.replace('/' as any);
            }
          }}
          onSuccessLogin={(_phone, redirectTo) => {
            router.replace((redirectTo || getDashboardRoute()) as any);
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
