import React from 'react';
import { StyleSheet } from 'react-native';
import { SafeAreaView, useSafeAreaInsets } from 'react-native-safe-area-context';

import { PublishPropertyForm } from '@/components/publish/publish-property-form';
import { ScreenHeader } from '@/components/ui/screen-header';
import { usePlatformConfig } from '@/context/platform-config-context';
import { useTheme } from '@/hooks/use-theme';
import { formatFcfa } from '@/types/property';

export default function PublishAgentScreen() {
  const theme = useTheme();
  const insets = useSafeAreaInsets();
  const { tarifs, paymentsEnabled } = usePlatformConfig();

  return (
    <SafeAreaView edges={['top']} style={[styles.container, { backgroundColor: theme.background }]}>
      <ScreenHeader
        title="Publier un bien (Agent)"
        subtitle={
          !paymentsEnabled
            ? 'Agent Immobilier Agréé • Paiements temporairement désactivés'
            : tarifs
            ? `Agent Immobilier Agréé • Tarif ${formatFcfa(tarifs.post_agent)}`
            : 'Agent Immobilier Agréé'
        }
      />
      <PublishPropertyForm mode="agent" bottomPadding={insets.bottom + 36} />
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1 },
});
