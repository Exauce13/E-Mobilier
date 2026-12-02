import { Image } from 'expo-image';
import { Heart, Lock, MapPin } from 'lucide-react-native';
import React from 'react';
import {
  Platform,
  Pressable,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { Spacing } from '@/constants/theme';
import { usePlatformConfig } from '@/context/platform-config-context';
import { useTheme } from '@/hooks/use-theme';
import { PropertyItem } from '@/types/property';

interface PropertyCardProps {
  property: PropertyItem;
  onPressDetails: (property: PropertyItem) => void;
  onPressCard?: (property: PropertyItem) => void;
  onToggleFavorite?: (id: string) => void;
  compact?: boolean;
}

export function PropertyCard({
  property,
  onPressDetails,
  onPressCard,
  onToggleFavorite,
  compact = false,
}: PropertyCardProps) {
  const theme = useTheme();
  const { paymentsEnabled } = usePlatformConfig();
  const isLocation = property.transactionType === 'location';
  const showUnlocked = property.isUnlocked || !paymentsEnabled;

  const typeLabel =
    property.type === 'parcelle'
      ? 'Parcelle'
      : property.type === 'chambre'
      ? 'Chambre'
      : 'Maison';
  const cardHeadline = `${typeLabel} ${isLocation ? 'à louer' : 'à vendre'}`;
  const discreetLocation = [property.location.quartier, property.location.commune]
    .filter(Boolean)
    .join(', ');

  return (
    <View
      style={[
        styles.cardContainer,
        compact && styles.cardContainerCompact,
        {
          backgroundColor: theme.cardBackground,
          borderColor: theme.cardBorder,
        },
      ]}>
      {/* Photo principale épurée (sans badges superposés) */}
      <Pressable
        onPress={() => (onPressCard ?? onPressDetails)(property)}
        style={[styles.imageContainer, compact && styles.imageContainerCompact]}>
        <Image
          source={property.image}
          style={styles.image}
          contentFit="cover"
          transition={220}
        />

        {/* Bouton Favori uniquement */}
        {onToggleFavorite ? (
          <Pressable
            accessibilityLabel={
              property.isFavorite ? 'Retirer des favoris' : 'Ajouter aux favoris'
            }
            style={({ pressed }) => [
              styles.favoriteButton,
              pressed && { opacity: 0.85, transform: [{ scale: 0.94 }] },
            ]}
            onPress={() => onToggleFavorite(property.id)}
            hitSlop={6}>
            <Heart
              size={18}
              color={property.isFavorite ? '#EF4444' : '#FFFFFF'}
              fill={property.isFavorite ? '#EF4444' : 'transparent'}
              strokeWidth={2.2}
            />
          </Pressable>
        ) : null}
      </Pressable>

      {/* Contenu essentiel : Type + Transaction, Prix, Localisation discrète, Action */}
      <View style={styles.contentContainer}>
        <View style={styles.mainInfo}>
          <Pressable onPress={() => (onPressCard ?? onPressDetails)(property)}>
            <Text numberOfLines={1} style={[styles.title, { color: theme.text }]}>
              {cardHeadline}
            </Text>
          </Pressable>

          <Text numberOfLines={1} style={[styles.priceText, { color: theme.primary }]}>
            {property.priceFormatted}
          </Text>

          {discreetLocation ? (
            <View style={styles.locationRow}>
              <MapPin size={12} color={theme.textSecondary} strokeWidth={2} />
              <Text
                numberOfLines={1}
                style={[styles.locationText, { color: theme.textSecondary }]}>
                {discreetLocation}
              </Text>
            </View>
          ) : null}
        </View>

        <View style={styles.actionsRow}>
          <Pressable
            style={({ pressed }) => [
              styles.actionButton,
              {
                backgroundColor: showUnlocked ? theme.badgeGreenBg : theme.primary,
              },
              pressed && styles.actionButtonPressed,
            ]}
            onPress={() => onPressDetails(property)}>
            {!showUnlocked ? (
              <Lock size={14} color="#FFFFFF" strokeWidth={2.2} />
            ) : null}
            <Text
              numberOfLines={1}
              style={[
                styles.actionButtonText,
                { color: showUnlocked ? theme.badgeGreenText : '#FFFFFF' },
              ]}>
              {showUnlocked
                ? 'Voir les détails'
                : property.unlockFee > 0
                ? `Voir les détails (${property.unlockFee} F)`
                : 'Voir les détails'}
            </Text>
          </Pressable>
        </View>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  cardContainer: {
    borderRadius: 18,
    borderWidth: 1,
    overflow: 'hidden',
    flex: 1,
    ...Platform.select({
      ios: {
        shadowColor: '#0F172A',
        shadowOffset: { width: 0, height: 6 },
        shadowOpacity: 0.07,
        shadowRadius: 14,
      },
      android: {
        elevation: 3,
      },
      web: {
        boxShadow: '0 6px 20px rgba(15, 23, 42, 0.06)',
      },
    }),
  },
  cardContainerCompact: {
    borderRadius: 16,
  },
  imageContainer: {
    position: 'relative',
    width: '100%',
    aspectRatio: 16 / 10,
    minHeight: 170,
    backgroundColor: '#E2E8F0',
  },
  imageContainerCompact: {
    aspectRatio: 16 / 10,
    minHeight: 155,
  },
  image: {
    width: '100%',
    height: '100%',
  },
  favoriteButton: {
    position: 'absolute',
    top: 10,
    right: 10,
    width: 38,
    height: 38,
    borderRadius: 19,
    backgroundColor: 'rgba(15, 23, 42, 0.52)',
    justifyContent: 'center',
    alignItems: 'center',
  },
  contentContainer: {
    padding: Spacing.three,
    gap: 14,
    flex: 1,
    justifyContent: 'space-between',
  },
  mainInfo: {
    gap: 6,
  },
  title: {
    fontSize: 16,
    fontWeight: '800',
    lineHeight: 22,
  },
  priceText: {
    fontSize: 18,
    fontWeight: '900',
    letterSpacing: -0.2,
  },
  locationRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    marginTop: 2,
  },
  locationText: {
    fontSize: 12,
    fontWeight: '500',
    flex: 1,
  },
  actionsRow: {
    flexDirection: 'row',
  },
  actionButton: {
    flex: 1,
    borderRadius: 12,
    paddingVertical: 11,
    paddingHorizontal: 14,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
  },
  actionButtonPressed: {
    opacity: 0.88,
    transform: [{ scale: 0.99 }],
  },
  actionButtonText: {
    fontSize: 13,
    fontWeight: '800',
  },
});
