import { router } from 'expo-router';
import React from 'react';
import { Modal, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { LoginView } from '@/components/auth/login-view';
import { RegisterView } from '@/components/auth/register-view';
import { useAuth } from '@/context/auth-context';
import { useTheme } from '@/hooks/use-theme';

export function AuthModal() {
  const theme = useTheme();
  const {
    authModalVisible,
    authModalMode,
    closeAuthModal,
    setAuthModalMode,
    getDashboardRoute,
  } = useAuth();

  if (!authModalVisible) return null;

  const handleLoginSuccess = (_phone?: string, redirectTo?: string) => {
    closeAuthModal();
    router.replace((redirectTo || getDashboardRoute()) as any);
  };

  const handleRegisterSuccess = (userData?: { role?: 'client_proprietaire' | 'agent_immobilier' }) => {
    closeAuthModal();
    const target = userData?.role === 'agent_immobilier' ? '/agent' : '/client';
    router.replace(target as any);
  };

  return (
    <Modal
      visible={authModalVisible}
      animationType="slide"
      presentationStyle="pageSheet"
      onRequestClose={closeAuthModal}>
      <SafeAreaView
        edges={['top', 'bottom']}
        style={[styles.container, { backgroundColor: theme.background }]}>
        <View style={styles.content}>
          {authModalMode === 'login' ? (
            <LoginView
              onNavigateToRegister={() => setAuthModalMode('register')}
              onBack={closeAuthModal}
              onSuccessLogin={handleLoginSuccess}
            />
          ) : (
            <RegisterView
              onNavigateToLogin={() => setAuthModalMode('login')}
              onBack={closeAuthModal}
              onSuccessRegister={handleRegisterSuccess}
            />
          )}
        </View>
      </SafeAreaView>
    </Modal>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
  },
  content: {
    flex: 1,
  },
});
