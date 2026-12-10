import { Play, Square, Volume2, VolumeX } from 'lucide-react-native';
import React, { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Switch, Text, View } from 'react-native';

import { useTheme } from '@/hooks/use-theme';
import { NotificationSoundService } from '@/services/notification-sound-service';

const VOLUME_STEPS = [0.25, 0.5, 0.75, 1.0];

export function NotificationSoundSettings() {
  const theme = useTheme();
  const [soundState, setSoundState] = useState(() => NotificationSoundService.getState());

  useEffect(() => {
    setSoundState(NotificationSoundService.getState());
    return NotificationSoundService.subscribe(() => {
      setSoundState(NotificationSoundService.getState());
    });
  }, []);

  const volumePercent = Math.round(soundState.volume * 100);

  const handleStepVolume = (delta: number) => {
    const next = Math.min(1, Math.max(0, Number((soundState.volume + delta).toFixed(2))));
    void NotificationSoundService.setVolume(next);
  };

  return (
    <View
      style={[
        styles.card,
        { backgroundColor: theme.cardBackground, borderColor: theme.cardBorder },
      ]}>
      <View style={styles.headerRow}>
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, flex: 1 }}>
          {soundState.enabled ? (
            <Volume2 size={18} color={theme.primary} />
          ) : (
            <VolumeX size={18} color={theme.textSecondary} />
          )}
          <View style={{ flex: 1 }}>
            <Text style={[styles.title, { color: theme.text }]}>Son des notifications</Text>
            <Text style={[styles.subtitle, { color: theme.textSecondary }]}>
              Sonnerie personnalisée (« 08 Valise.mp3 ») à chaque nouvelle alerte
            </Text>
          </View>
        </View>
        <Switch
          value={soundState.enabled}
          onValueChange={(val) => void NotificationSoundService.setEnabled(val)}
          trackColor={{ true: theme.primary }}
          accessibilityLabel="Activer ou désactiver la sonnerie des notifications"
        />
      </View>

      <View style={styles.volumeSection}>
        <View style={styles.volumeHeader}>
          <Text style={[styles.volumeLabel, { color: theme.text }]}>Volume de la sonnerie</Text>
          <Text style={[styles.volumeValue, { color: theme.primary }]}>{volumePercent}%</Text>
        </View>

        <View style={styles.volumeControls}>
          <Pressable
            onPress={() => handleStepVolume(-0.1)}
            style={[
              styles.stepBtn,
              { backgroundColor: theme.backgroundElement, borderColor: theme.cardBorder },
            ]}
            accessibilityLabel="Diminuer le volume">
            <Text style={[styles.stepBtnText, { color: theme.text }]}>−</Text>
          </Pressable>

          <View style={styles.presetsRow}>
            {VOLUME_STEPS.map((step) => {
              const active = Math.abs(soundState.volume - step) < 0.06;
              return (
                <Pressable
                  key={step}
                  onPress={() => void NotificationSoundService.setVolume(step)}
                  style={[
                    styles.presetPill,
                    {
                      backgroundColor: active ? theme.primary : theme.backgroundElement,
                      borderColor: active ? theme.primary : theme.cardBorder,
                    },
                  ]}>
                  <Text
                    style={{
                      color: active ? '#FFFFFF' : theme.text,
                      fontSize: 12,
                      fontWeight: '700',
                    }}>
                    {Math.round(step * 100)}%
                  </Text>
                </Pressable>
              );
            })}
          </View>

          <Pressable
            onPress={() => handleStepVolume(0.1)}
            style={[
              styles.stepBtn,
              { backgroundColor: theme.backgroundElement, borderColor: theme.cardBorder },
            ]}
            accessibilityLabel="Augmenter le volume">
            <Text style={[styles.stepBtnText, { color: theme.text }]}>+</Text>
          </Pressable>
        </View>
      </View>

      <View style={styles.previewRow}>
        <Pressable
          onPress={() => {
            if (soundState.isPlaying) {
              NotificationSoundService.stop();
            } else {
              void NotificationSoundService.playPreview();
            }
          }}
          style={[
            styles.previewBtn,
            {
              backgroundColor: soundState.isPlaying ? '#FEE2E2' : theme.primaryLight,
              borderColor: soundState.isPlaying ? '#FCA5A5' : theme.primary,
            },
          ]}>
          {soundState.isPlaying ? (
            <Square size={14} color="#B91C1C" />
          ) : (
            <Play size={14} color={theme.primaryDark} />
          )}
          <Text
            style={{
              color: soundState.isPlaying ? '#B91C1C' : theme.primaryDark,
              fontSize: 13,
              fontWeight: '800',
            }}>
            {soundState.isPlaying ? 'Arrêter l’aperçu' : 'Écouter un aperçu'}
          </Text>
        </Pressable>

        {soundState.isBlockedByBrowser && (
          <Text style={styles.blockedHint}>
            Votre navigateur a bloqué la lecture automatique. Cliquez sur « Écouter un aperçu » pour autoriser le son.
          </Text>
        )}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  card: {
    borderWidth: 1,
    borderRadius: 16,
    padding: 16,
    gap: 14,
  },
  headerRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 12,
  },
  title: { fontSize: 15, fontWeight: '800' },
  subtitle: { fontSize: 12, marginTop: 2 },
  volumeSection: { gap: 8 },
  volumeHeader: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  volumeLabel: { fontSize: 13, fontWeight: '700' },
  volumeValue: { fontSize: 13, fontWeight: '800' },
  volumeControls: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    flexWrap: 'wrap',
  },
  stepBtn: {
    width: 34,
    height: 34,
    borderRadius: 10,
    borderWidth: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
  stepBtnText: { fontSize: 16, fontWeight: '800' },
  presetsRow: { flexDirection: 'row', gap: 6, flex: 1, flexWrap: 'wrap' },
  presetPill: {
    paddingHorizontal: 10,
    paddingVertical: 7,
    borderRadius: 999,
    borderWidth: 1,
  },
  previewRow: { gap: 8 },
  previewBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 8,
    paddingVertical: 10,
    paddingHorizontal: 14,
    borderRadius: 12,
    borderWidth: 1,
    alignSelf: 'flex-start',
  },
  blockedHint: {
    fontSize: 11,
    color: '#B45309',
    fontWeight: '600',
  },
});
