import * as DocumentPicker from 'expo-document-picker';
import {
  Download,
  Eye,
  FileText,
  RefreshCw,
  Trash2,
  Upload,
  X,
} from 'lucide-react-native';
import React, { useEffect, useState } from 'react';
import {
  ActivityIndicator,
  Modal,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { useTheme } from '@/hooks/use-theme';
import { propertyDocumentsApi, proprietesApi } from '@/services/api';
import {
  PARCELLE_DOCUMENT_OPTIONS,
  type BackendProperty,
  type ParcelleDocumentType,
  type PropertyDocumentItem,
} from '@/types/api';
import { confirmDialog, showMessage } from '@/utils/dialog';

interface PropertyDocumentsManagerModalProps {
  property: BackendProperty | null;
  onClose: () => void;
  onDocumentsUpdated?: (propertyId: number, documents: PropertyDocumentItem[]) => void;
  onResubmitted?: (propertyId: number, message: string) => void;
}

function formatDocSize(bytes?: number | null): string {
  if (!bytes || bytes <= 0) return '';
  if (bytes < 1024 * 1024) return `${Math.max(1, Math.round(bytes / 1024))} Ko`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} Mo`;
}

async function appendDocFile(
  formData: FormData,
  field: string,
  asset: DocumentPicker.DocumentPickerAsset,
  fallbackName: string
) {
  const safeName = asset.name || fallbackName;
  const mimeType = asset.mimeType || 'application/pdf';
  if (Platform.OS === 'web') {
    const nativeWebFile =
      typeof File !== 'undefined' && (asset as any).file instanceof File
        ? ((asset as any).file as File)
        : undefined;
    if (nativeWebFile) {
      formData.append(field, nativeWebFile, safeName);
      return;
    }
    const response = await fetch(asset.uri);
    const blob = await response.blob();
    if (typeof File !== 'undefined') {
      formData.append(field, new File([blob], safeName, { type: blob.type || mimeType }), safeName);
    } else {
      formData.append(field, blob, safeName);
    }
  } else {
    formData.append(field, {
      uri: asset.uri,
      name: safeName,
      type: mimeType,
    } as any);
  }
}

export function PropertyDocumentsManagerModal({
  property,
  onClose,
  onDocumentsUpdated,
  onResubmitted,
}: PropertyDocumentsManagerModalProps) {
  const theme = useTheme();
  const [documents, setDocuments] = useState<PropertyDocumentItem[]>(property?.documents ?? []);
  const [addDocType, setAddDocType] = useState<ParcelleDocumentType>('titre_foncier');
  const [busyId, setBusyId] = useState<string | null>(null);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);

  useEffect(() => {
    setDocuments(property?.documents ?? []);
    setErrorMsg(null);
  }, [property]);

  if (!property) return null;

  const syncDocs = (nextDocs: PropertyDocumentItem[]) => {
    setDocuments(nextDocs);
    onDocumentsUpdated?.(property.id, nextDocs);
  };

  const handleOpen = async (doc: PropertyDocumentItem, inline: boolean) => {
    setBusyId(`open-${doc.id}`);
    setErrorMsg(null);
    try {
      const res = await propertyDocumentsApi.openSecureDocument(property.id, doc.id, {
        inline,
        fileName: doc.original_name || doc.nom || `document_${doc.id}`,
      });
      if (!res.success) {
        setErrorMsg(res.message || "Impossible d'ouvrir ce document.");
      }
    } finally {
      setBusyId(null);
    }
  };

  const handleAdd = async (docType: ParcelleDocumentType) => {
    setErrorMsg(null);
    const picked = await DocumentPicker.getDocumentAsync({
      type: ['application/pdf', 'image/*'],
      multiple: false,
      copyToCacheDirectory: true,
    });
    if (picked.canceled || !picked.assets?.length) return;

    setBusyId(`add-${docType}`);
    try {
      const fd = new FormData();
      fd.append('document_type', docType);
      await appendDocFile(fd, 'file', picked.assets[0], `${docType}.pdf`);
      const res = await propertyDocumentsApi.upload(property.id, fd);
      if (!res.success) {
        setErrorMsg(res.message || "Impossible d'ajouter ce document.");
        return;
      }
      if (res.data?.documents) {
        syncDocs(res.data.documents);
      }
      showMessage('Document ajouté', res.message || 'Le document a été enregistré avec succès.');
    } finally {
      setBusyId(null);
    }
  };

  const handleReplace = async (doc: PropertyDocumentItem) => {
    setErrorMsg(null);
    const picked = await DocumentPicker.getDocumentAsync({
      type: ['application/pdf', 'image/*'],
      multiple: false,
      copyToCacheDirectory: true,
    });
    if (picked.canceled || !picked.assets?.length) return;

    setBusyId(`replace-${doc.id}`);
    try {
      const fd = new FormData();
      if (doc.document_type) fd.append('document_type', doc.document_type);
      await appendDocFile(fd, 'file', picked.assets[0], `document_${doc.id}.pdf`);
      const res = await propertyDocumentsApi.replace(property.id, doc.id, fd);
      if (!res.success) {
        setErrorMsg(res.message || 'Impossible de remplacer ce document.');
        return;
      }
      if (res.data?.documents) {
        syncDocs(res.data.documents);
      }
      showMessage('Document remplacé', res.message || 'Le document a été remplacé avec succès.');
    } finally {
      setBusyId(null);
    }
  };

  const handleDelete = async (doc: PropertyDocumentItem) => {
    const label = doc.document_label || (doc.document_type || 'Document').replace(/_/g, ' ');
    const ok = await confirmDialog(
      'Supprimer ce document ?',
      `Voulez-vous supprimer « ${label} » de ce bien ?`,
      'Supprimer',
      'Annuler'
    );
    if (!ok) return;

    setBusyId(`delete-${doc.id}`);
    setErrorMsg(null);
    try {
      const res = await propertyDocumentsApi.remove(property.id, doc.id);
      if (!res.success) {
        setErrorMsg(res.message || 'Impossible de supprimer ce document.');
        return;
      }
      if (res.data?.documents) {
        syncDocs(res.data.documents);
      }
      showMessage('Document supprimé', res.message || 'Document supprimé avec succès.');
    } finally {
      setBusyId(null);
    }
  };

  const propTypeLabel =
    property.type === 'parcelle'
      ? 'Parcelle'
      : property.type === 'chambre'
      ? 'Chambre'
      : 'Maison';

  return (
    <Modal visible transparent animationType="fade" onRequestClose={onClose}>
      <View style={styles.backdrop}>
        <View
          style={[
            styles.card,
            { backgroundColor: theme.cardBackground, borderColor: theme.cardBorder },
          ]}>
          <View style={styles.header}>
            <View style={{ flex: 1 }}>
              <Text style={[styles.title, { color: theme.text }]}>
                Documents administratifs ({documents.length})
              </Text>
              <Text numberOfLines={1} style={{ color: theme.textSecondary, fontSize: 12, marginTop: 2 }}>
                {propTypeLabel} {property.transaction_type === 'location' ? 'à louer' : 'à vendre'} —{' '}
                {[property.quartier, property.commune].filter(Boolean).join(', ')}
              </Text>
            </View>
            <Pressable onPress={onClose} hitSlop={8} style={styles.closeBtn}>
              <X size={18} color={theme.textSecondary} strokeWidth={2.2} />
            </Pressable>
          </View>

          <ScrollView contentContainerStyle={styles.body} showsVerticalScrollIndicator={false}>
            {errorMsg ? (
              <View style={styles.errorBox}>
                <Text style={styles.errorText}>{errorMsg}</Text>
              </View>
            ) : null}

            {documents.length > 0 ? (
              <View style={{ gap: 10 }}>
                {documents.map((doc) => {
                  const label =
                    doc.document_label ||
                    PARCELLE_DOCUMENT_OPTIONS.find(
                      (o) => o.key === (doc.document_type || doc.type)
                    )?.label ||
                    (doc.document_type || doc.type || 'Document')
                      .replace(/_/g, ' ')
                      .toUpperCase();
                  const sizeText = formatDocSize(doc.file_size);
                  const isRowBusy =
                    busyId === `open-${doc.id}` ||
                    busyId === `replace-${doc.id}` ||
                    busyId === `delete-${doc.id}`;

                  return (
                    <View
                      key={doc.id}
                      style={[
                        styles.docRow,
                        {
                          backgroundColor: theme.backgroundElement,
                          borderColor: theme.cardBorder,
                        },
                      ]}>
                      <FileText size={16} color={theme.primary} strokeWidth={2} />
                      <View style={{ flex: 1, minWidth: 140 }}>
                        <Text style={{ color: theme.text, fontWeight: '800', fontSize: 13 }}>
                          {label}
                        </Text>
                        <Text
                          numberOfLines={1}
                          style={{ color: theme.textSecondary, fontSize: 11, marginTop: 1 }}>
                          {doc.original_name || doc.nom || 'Pièce justificative'}
                          {sizeText ? ` • ${sizeText}` : ''}
                        </Text>
                      </View>

                      {isRowBusy ? (
                        <ActivityIndicator size="small" color={theme.primary} />
                      ) : (
                        <View style={styles.rowActions}>
                          <Pressable
                            onPress={() => void handleOpen(doc, true)}
                            style={[styles.chipBtn, { backgroundColor: theme.primaryLight }]}>
                            <Eye size={12} color={theme.primaryDark} strokeWidth={2.2} />
                            <Text style={[styles.chipBtnText, { color: theme.primaryDark }]}>
                              Consulter
                            </Text>
                          </Pressable>

                          <Pressable
                            onPress={() => void handleOpen(doc, false)}
                            style={[
                              styles.chipBtn,
                              {
                                backgroundColor: theme.cardBackground,
                                borderWidth: 1,
                                borderColor: theme.cardBorder,
                              },
                            ]}>
                            <Download size={12} color={theme.text} strokeWidth={2.2} />
                            <Text style={[styles.chipBtnText, { color: theme.text }]}>
                              Télécharger
                            </Text>
                          </Pressable>

                          <Pressable
                            onPress={() => void handleReplace(doc)}
                            style={[styles.chipBtn, { backgroundColor: '#FEF3C7' }]}>
                            <RefreshCw size={12} color="#92400E" strokeWidth={2.2} />
                            <Text style={[styles.chipBtnText, { color: '#92400E' }]}>
                              Remplacer
                            </Text>
                          </Pressable>

                          <Pressable
                            onPress={() => void handleDelete(doc)}
                            style={[styles.chipBtn, { backgroundColor: '#FEE2E2' }]}>
                            <Trash2 size={12} color="#B91C1C" strokeWidth={2.2} />
                            <Text style={[styles.chipBtnText, { color: '#B91C1C' }]}>
                              Supprimer
                            </Text>
                          </Pressable>
                        </View>
                      )}
                    </View>
                  );
                })}
              </View>
            ) : (
              <Text style={{ color: theme.textSecondary, fontSize: 13 }}>
                Aucun document administratif enregistré pour ce bien.
              </Text>
            )}

            {/* Formulaire d'ajout réservé à l'espace de gestion */}
            <View style={[styles.addBox, { borderColor: theme.primary }]}>
              <Text style={{ color: theme.text, fontSize: 13, fontWeight: '800' }}>
                Ajouter un document administratif (facultatif)
              </Text>
              <View style={styles.typePillsWrap}>
                {PARCELLE_DOCUMENT_OPTIONS.map((opt) => {
                  const active = addDocType === opt.key;
                  return (
                    <Pressable
                      key={opt.key}
                      onPress={() => setAddDocType(opt.key)}
                      style={[
                        styles.typePill,
                        {
                          backgroundColor: active ? theme.primary : theme.backgroundElement,
                          borderColor: active ? theme.primary : theme.cardBorder,
                        },
                      ]}>
                      <Text
                        style={{
                          color: active ? '#FFFFFF' : theme.text,
                          fontSize: 11,
                          fontWeight: '700',
                        }}>
                        {opt.label}
                      </Text>
                    </Pressable>
                  );
                })}
              </View>
              <Pressable
                disabled={busyId !== null}
                onPress={() => void handleAdd(addDocType)}
                style={[styles.uploadBtn, { backgroundColor: theme.primaryLight }]}>
                <Upload size={15} color={theme.primaryDark} strokeWidth={2.2} />
                <Text style={{ color: theme.primaryDark, fontWeight: '800', fontSize: 12 }}>
                  {busyId === `add-${addDocType}`
                    ? 'Envoi en cours...'
                    : `Joindre « ${
                        PARCELLE_DOCUMENT_OPTIONS.find((o) => o.key === addDocType)?.label
                      } »`}
                </Text>
              </Pressable>
            </View>
          </ScrollView>

          {property.status === 'rejected' && (
            <View style={{ paddingTop: 10, borderTopWidth: 1, borderTopColor: theme.cardBorder }}>
              <Pressable
                disabled={busyId !== null}
                onPress={async () => {
                  setBusyId('resubmit');
                  setErrorMsg(null);
                  try {
                    const res = await proprietesApi.resubmit(property.id);
                    if (res.success) {
                      onResubmitted?.(
                        property.id,
                        res.message || 'Votre publication a été soumise à nouveau pour validation.'
                      );
                      onClose();
                    } else {
                      setErrorMsg(res.message || 'Impossible de soumettre à nouveau.');
                    }
                  } finally {
                    setBusyId(null);
                  }
                }}
                style={{
                  backgroundColor: theme.primary,
                  paddingVertical: 12,
                  borderRadius: 12,
                  alignItems: 'center',
                  opacity: busyId === 'resubmit' ? 0.7 : 1,
                }}>
                <Text style={{ color: '#FFFFFF', fontSize: 13, fontWeight: '800' }}>
                  {busyId === 'resubmit'
                    ? 'Soumission en cours...'
                    : 'Soumettre à nouveau pour validation'}
                </Text>
              </Pressable>
            </View>
          )}
        </View>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  backdrop: {
    flex: 1,
    backgroundColor: 'rgba(15, 23, 42, 0.7)',
    justifyContent: 'center',
    alignItems: 'center',
    padding: 18,
  },
  card: {
    width: '100%',
    maxWidth: 620,
    maxHeight: '86%',
    borderRadius: 20,
    borderWidth: 1,
    overflow: 'hidden',
  },
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    paddingHorizontal: 18,
    paddingVertical: 14,
    borderBottomWidth: 1,
    borderBottomColor: 'rgba(148, 163, 184, 0.2)',
  },
  title: {
    fontSize: 16,
    fontWeight: '900',
  },
  closeBtn: {
    width: 32,
    height: 32,
    borderRadius: 10,
    alignItems: 'center',
    justifyContent: 'center',
  },
  body: {
    padding: 18,
    gap: 14,
  },
  errorBox: {
    backgroundColor: '#FEF2F2',
    borderColor: '#FECACA',
    borderWidth: 1,
    borderRadius: 10,
    padding: 10,
  },
  errorText: {
    color: '#B91C1C',
    fontSize: 12,
    fontWeight: '700',
  },
  docRow: {
    flexDirection: 'row',
    alignItems: 'center',
    flexWrap: 'wrap',
    gap: 10,
    padding: 12,
    borderRadius: 12,
    borderWidth: 1,
  },
  rowActions: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 6,
    alignItems: 'center',
  },
  chipBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    paddingHorizontal: 9,
    paddingVertical: 6,
    borderRadius: 8,
  },
  chipBtnText: {
    fontSize: 11,
    fontWeight: '800',
  },
  addBox: {
    borderWidth: 1,
    borderStyle: 'dashed',
    borderRadius: 14,
    padding: 14,
    gap: 10,
    marginTop: 4,
  },
  typePillsWrap: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 6,
  },
  typePill: {
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 10,
    borderWidth: 1,
  },
  uploadBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 8,
    paddingVertical: 11,
    paddingHorizontal: 14,
    borderRadius: 10,
  },
});
