import { Image } from 'expo-image';
import { AlertTriangle, Calendar, CheckCircle2, Clock, Edit3, History, RefreshCw, X } from 'lucide-react-native';
import React, { useEffect, useState } from 'react';
import { ActivityIndicator, Modal, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';

import { getStorageBaseUrl, proprietesApi } from '@/services/api';
import type { BackendProperty, PropertyModerationHistoryItem } from '@/types/api';

interface RejectionDetailModalProps {
  visible: boolean;
  property: BackendProperty | null;
  propertyId?: number | null;
  onClose: () => void;
  onEditAndResubmit: (property: BackendProperty) => void;
}

function formatFcfa(v: number | string | undefined): string {
  const n = Number(v ?? 0);
  if (!Number.isFinite(n)) return '0 FCFA';
  return `${Math.round(n).toLocaleString('fr-FR')} FCFA`;
}

function formatDateFr(iso?: string | null): string {
  if (!iso) return 'Date non renseignée';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return 'Date non renseignée';
  return d.toLocaleDateString('fr-FR', {
    day: '2-digit',
    month: 'long',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function resolveMediaUrl(url?: string | null): string | null {
  if (!url) return null;
  if (url.startsWith('http://') || url.startsWith('https://')) return url;
  const base = getStorageBaseUrl();
  if (!base) return url;
  return `${base}${url.startsWith('/') ? '' : '/'}${url}`;
}

export function RejectionDetailModal({
  visible,
  property,
  propertyId,
  onClose,
  onEditAndResubmit,
}: RejectionDetailModalProps) {
  const [loading, setLoading] = useState(false);
  const [histories, setHistories] = useState<PropertyModerationHistoryItem[]>([]);
  const [loadedProp, setLoadedProp] = useState<BackendProperty | null>(property);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);

  const targetId = property?.id ?? propertyId ?? null;

  useEffect(() => {
    setLoadedProp(property);
  }, [property]);

  useEffect(() => {
    if (!visible || !targetId) return;
    let active = true;
    setLoading(true);
    setErrorMsg(null);

    void (async () => {
      try {
        const [histRes, propRes] = await Promise.all([
          proprietesApi.getModerationHistory(targetId),
          property ? Promise.resolve(null) : proprietesApi.getById(targetId),
        ]);
        if (!active) return;
        if (histRes.success && histRes.data) {
          setHistories(histRes.data.histories || []);
          if (!property && propRes?.success && propRes.data) {
            setLoadedProp(propRes.data);
          } else if (!property && histRes.data.propriete) {
            const p = histRes.data.propriete;
            setLoadedProp({
              id: p.id,
              user_id: 0,
              type: p.type as any,
              transaction_type: p.transaction_type as any,
              commune: p.commune,
              quartier: p.quartier,
              prix: p.prix,
              status: p.status,
              motif_rejet: p.motif_rejet,
              rejected_at: p.rejected_at,
              resubmitted_at: p.resubmitted_at,
              media: p.cover_media ? [p.cover_media] : [],
            });
          }
        } else if (!histRes.success) {
          setErrorMsg(histRes.message || 'Impossible de charger les détails du rejet.');
        }
      } finally {
        if (active) setLoading(false);
      }
    })();

    return () => {
      active = false;
    };
  }, [visible, targetId, property]);

  const currentProp = loadedProp;
  const coverUrl = resolveMediaUrl(currentProp?.media?.[0]?.media_url);
  const title = currentProp
    ? `${String(currentProp.type || 'Bien').toUpperCase()} (${currentProp.transaction_type === 'vente' ? 'Vente' : 'Location'}) — ${currentProp.commune}${currentProp.quartier ? `, ${currentProp.quartier}` : ''}`
    : `Publication #${targetId ?? ''}`;

  const latestRejectionHistory = histories.find((h) => h.action === 'rejected');
  const displayMotif =
    currentProp?.motif_rejet ||
    latestRejectionHistory?.motif ||
    'Aucun motif détaillé n’a été enregistré.';
  const displayRejectedAt =
    currentProp?.rejected_at || latestRejectionHistory?.created_at || currentProp?.updated_at;

  const isRejected = currentProp?.status === 'rejected';

  return (
    <Modal visible={visible} transparent animationType="fade" onRequestClose={onClose}>
      <View style={styles.backdrop}>
        <View style={styles.card}>
          <View style={styles.header}>
            <View style={{ flex: 1 }}>
              <Text style={styles.headerTitle}>Décision de modération</Text>
              <Text style={styles.headerSub}>Détails et motif du rejet</Text>
            </View>
            <Pressable onPress={onClose} style={styles.closeBtn} accessibilityLabel="Fermer">
              <X size={18} color="#0F172A" />
            </Pressable>
          </View>

          {loading ? (
            <View style={styles.centerBox}>
              <ActivityIndicator size="large" color="#008751" />
              <Text style={styles.mutedText}>Chargement des détails...</Text>
            </View>
          ) : errorMsg ? (
            <View style={styles.centerBox}>
              <Text style={styles.errorText}>{errorMsg}</Text>
            </View>
          ) : (
            <ScrollView style={{ maxHeight: 500 }} contentContainerStyle={{ gap: 14 }}>
              {/* Aperçu de la publication */}
              <View style={styles.previewRow}>
                {coverUrl ? (
                  <Image source={{ uri: coverUrl }} style={styles.thumb} contentFit="cover" />
                ) : (
                  <View style={[styles.thumb, styles.thumbPlaceholder]}>
                    <Text style={styles.thumbPlaceholderText}>Aperçu</Text>
                  </View>
                )}
                <View style={{ flex: 1, gap: 4 }}>
                  <View style={styles.statusRow}>
                    <View style={isRejected ? styles.rejectedBadge : styles.pendingBadge}>
                      <Text style={isRejected ? styles.rejectedBadgeText : styles.pendingBadgeText}>
                        {isRejected
                          ? 'Rejetée'
                          : currentProp?.status === 'published'
                          ? 'Publiée'
                          : 'En attente de validation'}
                      </Text>
                    </View>
                    {currentProp?.id ? (
                      <Text style={styles.refText}>PUB-{String(currentProp.id).padStart(5, '0')}</Text>
                    ) : null}
                  </View>
                  <Text style={styles.propTitle}>{title}</Text>
                  {currentProp?.prix !== undefined ? (
                    <Text style={styles.propPrice}>{formatFcfa(currentProp.prix)}</Text>
                  ) : null}
                </View>
              </View>

              {/* Date de décision */}
              <View style={styles.metaBox}>
                <Calendar size={15} color="#64748B" />
                <Text style={styles.metaText}>
                  Date du rejet : <Text style={styles.metaBold}>{formatDateFr(displayRejectedAt)}</Text>
                </Text>
              </View>

              {/* Motif détaillé bien visible */}
              <View style={styles.motifBox}>
                <View style={styles.motifHeader}>
                  <AlertTriangle size={16} color="#B91C1C" />
                  <Text style={styles.motifLabel}>Motif communiqué par le Super Admin</Text>
                </View>
                <Text style={styles.motifText}>{displayMotif}</Text>
                <Text style={styles.guidanceText}>
                  Apportez les corrections nécessaires sur votre annonce (description, prix, localisation ou pièces justificatives), puis soumettez-la à nouveau pour validation.
                </Text>
              </View>

              {/* Historique des décisions */}
              {histories.length > 0 && (
                <View style={styles.historyBox}>
                  <View style={styles.historyHeader}>
                    <History size={15} color="#0F172A" />
                    <Text style={styles.historyTitle}>Historique de modération</Text>
                  </View>
                  <View style={{ gap: 8 }}>
                    {histories.map((h) => {
                      const isRej = h.action === 'rejected';
                      const isApp = h.action === 'approved';
                      const Icon = isRej ? AlertTriangle : isApp ? CheckCircle2 : RefreshCw;
                      const color = isRej ? '#DC2626' : isApp ? '#059669' : '#D97706';
                      const label = isRej
                        ? 'Rejetée'
                        : isApp
                        ? 'Approuvée et publiée'
                        : 'Corrigée et soumise à nouveau';
                      return (
                        <View key={h.id} style={styles.historyItem}>
                          <Icon size={14} color={color} style={{ marginTop: 2 }} />
                          <View style={{ flex: 1, gap: 2 }}>
                            <View style={styles.historyItemTop}>
                              <Text style={[styles.historyAction, { color }]}>{label}</Text>
                              <Text style={styles.historyDate}>{formatDateFr(h.created_at)}</Text>
                            </View>
                            {h.actor_name ? (
                              <Text style={styles.historyActor}>
                                Par {h.actor_name}
                                {h.actor_role ? ` (${h.actor_role})` : ''}
                              </Text>
                            ) : null}
                            {h.motif ? <Text style={styles.historyMotif}>Motif : {h.motif}</Text> : null}
                          </View>
                        </View>
                      );
                    })}
                  </View>
                </View>
              )}
            </ScrollView>
          )}

          <View style={styles.footer}>
            <Pressable onPress={onClose} style={styles.secondaryBtn}>
              <Text style={styles.secondaryBtnText}>Fermer</Text>
            </Pressable>
            {currentProp && isRejected && (
              <Pressable
                onPress={() => {
                  onClose();
                  onEditAndResubmit(currentProp);
                }}
                style={styles.primaryBtn}>
                <Edit3 size={15} color="#FFFFFF" />
                <Text style={styles.primaryBtnText}>Modifier et soumettre à nouveau</Text>
              </Pressable>
            )}
          </View>
        </View>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  backdrop: {
    flex: 1,
    backgroundColor: 'rgba(15, 23, 42, 0.55)',
    justifyContent: 'center',
    alignItems: 'center',
    padding: 16,
  },
  card: {
    width: '100%',
    maxWidth: 560,
    backgroundColor: '#FFFFFF',
    borderRadius: 16,
    padding: 20,
    gap: 14,
    shadowColor: '#000',
    shadowOpacity: 0.15,
    shadowRadius: 20,
    elevation: 8,
  },
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    borderBottomWidth: 1,
    borderBottomColor: '#E2E8F0',
    paddingBottom: 12,
  },
  headerTitle: { fontSize: 17, fontWeight: '800', color: '#0F172A' },
  headerSub: { fontSize: 12, color: '#64748B', marginTop: 2 },
  closeBtn: {
    width: 34,
    height: 34,
    borderRadius: 17,
    backgroundColor: '#F1F5F9',
    alignItems: 'center',
    justifyContent: 'center',
  },
  centerBox: { paddingVertical: 32, alignItems: 'center', gap: 10 },
  mutedText: { fontSize: 13, color: '#64748B' },
  errorText: { fontSize: 13, color: '#DC2626', fontWeight: '600', textAlign: 'center' },
  previewRow: { flexDirection: 'row', gap: 12, alignItems: 'center' },
  thumb: { width: 78, height: 78, borderRadius: 12, backgroundColor: '#F1F5F9' },
  thumbPlaceholder: { alignItems: 'center', justifyContent: 'center', borderWidth: 1, borderColor: '#E2E8F0' },
  thumbPlaceholderText: { fontSize: 11, color: '#94A3B8', fontWeight: '600' },
  statusRow: { flexDirection: 'row', alignItems: 'center', gap: 8, flexWrap: 'wrap' },
  rejectedBadge: {
    backgroundColor: '#FEE2E2',
    borderColor: '#FCA5A5',
    borderWidth: 1,
    paddingHorizontal: 10,
    paddingVertical: 3,
    borderRadius: 999,
  },
  rejectedBadgeText: { color: '#B91C1C', fontSize: 11, fontWeight: '800' },
  pendingBadge: {
    backgroundColor: '#FEF3C7',
    borderColor: '#FCD34D',
    borderWidth: 1,
    paddingHorizontal: 10,
    paddingVertical: 3,
    borderRadius: 999,
  },
  pendingBadgeText: { color: '#B45309', fontSize: 11, fontWeight: '800' },
  refText: { fontSize: 11, fontWeight: '700', color: '#64748B' },
  propTitle: { fontSize: 14, fontWeight: '700', color: '#0F172A' },
  propPrice: { fontSize: 14, fontWeight: '800', color: '#008751' },
  metaBox: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    backgroundColor: '#F8FAFC',
    borderRadius: 10,
    paddingHorizontal: 12,
    paddingVertical: 8,
    borderWidth: 1,
    borderColor: '#E2E8F0',
  },
  metaText: { fontSize: 12, color: '#475569' },
  metaBold: { fontWeight: '700', color: '#0F172A' },
  motifBox: {
    backgroundColor: '#FEF2F2',
    borderWidth: 1,
    borderColor: '#FECACA',
    borderRadius: 12,
    padding: 14,
    gap: 8,
  },
  motifHeader: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  motifLabel: { fontSize: 13, fontWeight: '800', color: '#991B1B' },
  motifText: { fontSize: 14, lineHeight: 20, color: '#7F1D1D', fontWeight: '600' },
  guidanceText: { fontSize: 12, lineHeight: 17, color: '#991B1B', opacity: 0.9 },
  historyBox: {
    backgroundColor: '#F8FAFC',
    borderRadius: 12,
    padding: 12,
    borderWidth: 1,
    borderColor: '#E2E8F0',
    gap: 10,
  },
  historyHeader: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  historyTitle: { fontSize: 13, fontWeight: '800', color: '#0F172A' },
  historyItem: {
    flexDirection: 'row',
    gap: 8,
    paddingTop: 8,
    borderTopWidth: 1,
    borderTopColor: '#E2E8F0',
  },
  historyItemTop: { flexDirection: 'row', justifyContent: 'space-between', flexWrap: 'wrap', gap: 6 },
  historyAction: { fontSize: 12, fontWeight: '800' },
  historyDate: { fontSize: 11, color: '#64748B' },
  historyActor: { fontSize: 11, color: '#475569' },
  historyMotif: { fontSize: 12, color: '#7F1D1D', marginTop: 2 },
  footer: {
    flexDirection: 'row',
    justifyContent: 'flex-end',
    flexWrap: 'wrap',
    gap: 10,
    borderTopWidth: 1,
    borderTopColor: '#E2E8F0',
    paddingTop: 12,
  },
  secondaryBtn: {
    paddingHorizontal: 14,
    paddingVertical: 10,
    borderRadius: 10,
    borderWidth: 1,
    borderColor: '#CBD5E1',
    backgroundColor: '#FFFFFF',
  },
  secondaryBtnText: { fontSize: 13, fontWeight: '700', color: '#334155' },
  primaryBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    paddingHorizontal: 16,
    paddingVertical: 10,
    borderRadius: 10,
    backgroundColor: '#008751',
  },
  primaryBtnText: { fontSize: 13, fontWeight: '700', color: '#FFFFFF' },
});
