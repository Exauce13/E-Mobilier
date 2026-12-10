import React, { useState } from 'react';
import { ActivityIndicator, Platform, Pressable, StyleSheet, Text, View } from 'react-native';

export type ActionIconVariant = 'info' | 'docs' | 'edit' | 'delete';

interface ActionIconButtonProps {
  variant: ActionIconVariant;
  tooltip: string;
  ariaLabel: string;
  onPress: () => void;
  icon: React.ReactNode;
  badgeCount?: number;
  disabled?: boolean;
  loading?: boolean;
  isDark?: boolean;
}

const PALETTE: Record<
  ActionIconVariant,
  {
    bgLight: string;
    bgDark: string;
    hoverLight: string;
    hoverDark: string;
    borderLight: string;
    borderDark: string;
    badgeBg: string;
  }
> = {
  info: {
    bgLight: 'rgba(37, 99, 235, 0.09)',
    bgDark: 'rgba(59, 130, 246, 0.14)',
    hoverLight: 'rgba(37, 99, 235, 0.18)',
    hoverDark: 'rgba(59, 130, 246, 0.26)',
    borderLight: 'rgba(37, 99, 235, 0.25)',
    borderDark: 'rgba(59, 130, 246, 0.30)',
    badgeBg: '#2563EB',
  },
  docs: {
    bgLight: 'rgba(217, 119, 6, 0.10)',
    bgDark: 'rgba(245, 158, 11, 0.15)',
    hoverLight: 'rgba(217, 119, 6, 0.20)',
    hoverDark: 'rgba(245, 158, 11, 0.28)',
    borderLight: 'rgba(217, 119, 6, 0.28)',
    borderDark: 'rgba(245, 158, 11, 0.32)',
    badgeBg: '#D97706',
  },
  edit: {
    bgLight: 'rgba(0, 135, 81, 0.10)',
    bgDark: 'rgba(16, 185, 129, 0.14)',
    hoverLight: 'rgba(0, 135, 81, 0.20)',
    hoverDark: 'rgba(16, 185, 129, 0.26)',
    borderLight: 'rgba(0, 135, 81, 0.26)',
    borderDark: 'rgba(16, 185, 129, 0.30)',
    badgeBg: '#008751',
  },
  delete: {
    bgLight: 'rgba(220, 38, 38, 0.09)',
    bgDark: 'rgba(248, 113, 113, 0.12)',
    hoverLight: 'rgba(220, 38, 38, 0.18)',
    hoverDark: 'rgba(248, 113, 113, 0.24)',
    borderLight: 'rgba(220, 38, 38, 0.24)',
    borderDark: 'rgba(248, 113, 113, 0.28)',
    badgeBg: '#DC2626',
  },
};

export function ActionIconButton({
  variant,
  tooltip,
  ariaLabel,
  onPress,
  icon,
  badgeCount,
  disabled = false,
  loading = false,
  isDark = false,
}: ActionIconButtonProps) {
  const [hovered, setHovered] = useState(false);
  const colors = PALETTE[variant];

  const bg = hovered
    ? isDark
      ? colors.hoverDark
      : colors.hoverLight
    : isDark
    ? colors.bgDark
    : colors.bgLight;
  const borderColor = isDark ? colors.borderDark : colors.borderLight;

  return (
    <View style={styles.wrap}>
      {hovered && Platform.OS === 'web' ? (
        <View pointerEvents="none" style={styles.tooltipBubble}>
          <Text style={styles.tooltipText}>{tooltip}</Text>
        </View>
      ) : null}

      <Pressable
        onPress={onPress}
        disabled={disabled || loading}
        hitSlop={6}
        accessibilityRole="button"
        accessibilityLabel={ariaLabel}
        onHoverIn={() => setHovered(true)}
        onHoverOut={() => setHovered(false)}
        {...(Platform.OS === 'web' ? ({ title: tooltip } as any) : {})}
        style={({ pressed }) => [
          styles.btn,
          {
            backgroundColor: bg,
            borderColor,
            opacity: disabled ? 0.5 : pressed ? 0.82 : 1,
          },
          Platform.OS === 'web'
            ? ({
                cursor: disabled ? 'not-allowed' : 'pointer',
                transform: hovered ? [{ scale: 1.06 }] : [{ scale: 1 }],
              } as any)
            : null,
        ]}>
        {loading ? <ActivityIndicator size="small" color={colors.badgeBg} /> : icon}
      </Pressable>

      {typeof badgeCount === 'number' && badgeCount > 0 ? (
        <View pointerEvents="none" style={[styles.badge, { backgroundColor: colors.badgeBg }]}>
          <Text style={styles.badgeText}>{badgeCount > 99 ? '99+' : badgeCount}</Text>
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: {
    position: 'relative',
    alignItems: 'center',
    justifyContent: 'center',
  },
  btn: {
    width: 38,
    height: 38,
    borderRadius: 11,
    borderWidth: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
  badge: {
    position: 'absolute',
    top: -5,
    right: -5,
    minWidth: 18,
    height: 18,
    borderRadius: 9,
    paddingHorizontal: 4,
    alignItems: 'center',
    justifyContent: 'center',
    borderWidth: 1.5,
    borderColor: '#FFFFFF',
  },
  badgeText: {
    color: '#FFFFFF',
    fontSize: 10,
    fontWeight: '800',
  },
  tooltipBubble: {
    position: 'absolute',
    bottom: 44,
    backgroundColor: '#0F172A',
    borderRadius: 7,
    paddingHorizontal: 8,
    paddingVertical: 4,
    zIndex: 40,
    ...(Platform.OS === 'web' ? ({ whiteSpace: 'nowrap' } as any) : {}),
  },
  tooltipText: {
    color: '#F8FAFC',
    fontSize: 11,
    fontWeight: '700',
  },
});
