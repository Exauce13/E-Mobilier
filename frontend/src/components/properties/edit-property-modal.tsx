import * as DocumentPicker from 'expo-document-picker';
import { Image } from 'expo-image';
import * as ImagePicker from 'expo-image-picker';
import { Eye, FilePlus2, ImagePlus, RefreshCw, Trash2, X } from 'lucide-react-native';
import React, { useEffect, useState } from 'react';
import {
  ActivityIndicator,
  Modal,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Switch,
  Text,
  TextInput,
  View,
} from 'react-native';

import { useTheme } from '@/hooks/use-theme';
import { getStorageBaseUrl, propertyDocumentsApi, proprietesApi } from '@/services/api';
import type {
  BackendProperty,
  PropertyDocumentItem,
  PropertyMediaItem,
  PropertyTypeBackend,
  RentalPeriodBackend,
  TransactionTypeBackend,
} from '@/types/api';
import { resolveStorageUrl } from '@/types/property';
import { showMessage } from '@/utils/dialog';
import {
  isPositiveIntegerDigits,
  isValidArrondissement,
  isValidQuartier,
  isValidRentalAvanceMonths,
} from '@/utils/validation';

interface EditPropertyModalProps {
  property: BackendProperty | null;
  onClose: () => void;
  onSaved: (updated: BackendProperty, message: string) => void;
}

interface NewPickedPhoto {
  localId: string;
  uri: string;
  name: string;
  mimeType: string;
  size?: number;
  webFile?: File;
}

interface NewPickedDocument {
  localId: string;
  uri: string;
  name: string;
  mimeType: string;
  size?: number;
  docType: string;
  webFile?: File;
}

const DOC_TYPES = [
  { key: 'titre_foncier', label: 'Titre foncier' },
  { key: 'convention_vente', label: 'Convention de vente' },
  { key: 'plan_cadastral', label: 'Plan cadastral' },
  { key: 'permis_habiter', label: 'Permis d’habiter' },
  { key: 'attestation_recasement', label: 'Attestation de recasement' },
  { key: 'autre', label: 'Autre document' },
] as const;

const ALLOWED_IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp'];
const ALLOWED_DOC_EXT = ['pdf', 'jpg', 'jpeg', 'png'];
const MAX_PHOTO_BYTES = 20 * 1024 * 1024;
const MAX_DOC_BYTES = 12 * 1024 * 1024;

function getExt(name: string, mime?: string): string {
  const parts = name.toLowerCase().split('.');
  if (parts.length > 1) return parts[parts.length - 1];
  if (mime === 'application/pdf') return 'pdf';
  if (mime === 'image/png') return 'png';
  if (mime === 'image/webp') return 'webp';
  return 'jpg';
}

async function appendFileToFormData(
  formData: FormData,
  field: string,
  file: { uri: string; name: string; mimeType: string; webFile?: File }
) {
  if (Platform.OS === 'web') {
    if (typeof File !== 'undefined' && file.webFile instanceof File) {
      formData.append(field, file.webFile, file.name);
      return;
    }
    const resp = await fetch(file.uri);
    const blob = await resp.blob();
    formData.append(field, blob, file.name);
    return;
  }
  formData.append(field, {
    uri: file.uri,
    name: file.name,
    type: file.mimeType,
  } as any);
}

export function EditPropertyModal({ property, onClose, onSaved }: EditPropertyModalProps) {
  const theme = useTheme();
  const storageBaseUrl = getStorageBaseUrl();

  const [propType, setPropType] = useState<PropertyTypeBackend>('maison');
  const [transactionType, setTransactionType] = useState<TransactionTypeBackend>('vente');
  const [commune, setCommune] = useState('');
  const [arrondissement, setArrondissement] = useState('');
  const [quartier, setQuartier] = useState('');
  const [locationDetails, setLocationDetails] = useState('');
  const [accessibilite, setAccessibilite] = useState('');
  const [eauCourant, setEauCourant] = useState('');
  const [surface, setSurface] = useState('');
  const [nombresChambres, setNombresChambres] = useState('');
  const [parcelleUsage, setParcelleUsage] = useState('');
  const [prix, setPrix] = useState('');
  const [avanceMois, setAvanceMois] = useState('1');
  const [rentalPeriod, setRentalPeriod] = useState<RentalPeriodBackend>('mensuel');
  const [rentalDurationMin, setRentalDurationMin] = useState('');
  const [rentalConditions, setRentalConditions] = useState('');
  const [isNegotiable, setIsNegotiable] = useState(false);
  const [description, setDescription] = useState('');

  // Médias existants / supprimés / ajoutés
  const [existingMedia, setExistingMedia] = useState<PropertyMediaItem[]>([]);
  const [deletedMediaIds, setDeletedMediaIds] = useState<number[]>([]);
  const [newPhotos, setNewPhotos] = useState<NewPickedPhoto[]>([]);

  // Documents existants / supprimés / ajoutés
  const [existingDocs, setExistingDocs] = useState<PropertyDocumentItem[]>([]);
  const [deletedDocIds, setDeletedDocIds] = useState<number[]>([]);
  const [newDocs, setNewDocs] = useState<NewPickedDocument[]>([]);
  const [selectedDocType, setSelectedDocType] = useState<string>('titre_foncier');

  const [saving, setSaving] = useState(false);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);

  useEffect(() => {
    if (!property) return;
    setPropType((property.type as PropertyTypeBackend) || 'maison');
    setTransactionType((property.transaction_type as TransactionTypeBackend) || 'vente');
    setCommune(property.commune || '');
    setArrondissement(property.arrondissement || '');
    setQuartier(property.quartier || '');
    setLocationDetails(property.location_details || '');
    setAccessibilite(property.accessibilite || '');
    setEauCourant(property.eau_courant || '');
    setSurface(property.surface ? String(property.surface) : '');
    setNombresChambres(
      property.nombres_chambres !== null && property.nombres_chambres !== undefined
        ? String(property.nombres_chambres)
        : ''
    );
    setParcelleUsage(property.parcelle_usage || '');
    setPrix(property.prix ? String(property.prix) : '');
    setAvanceMois(property.avance_mois ? String(property.avance_mois) : '1');
    setRentalPeriod((property.rental_period as RentalPeriodBackend) || 'mensuel');
    setRentalDurationMin(property.rental_duration_min ? String(property.rental_duration_min) : '');
    setRentalConditions(property.rental_conditions || '');
    setIsNegotiable(Boolean(property.is_negotiable));
    setDescription(property.description || '');

    setExistingMedia((property.media || []).filter((m) => m.media_type !== 'video'));
    setDeletedMediaIds([]);
    setNewPhotos([]);

    setExistingDocs(property.documents || []);
    setDeletedDocIds([]);
    setNewDocs([]);
    setErrorMsg(null);
  }, [property]);

  const handlePickPhotos = async (replaceMediaId?: number) => {
    const res = await ImagePicker.launchImageLibraryAsync({
      mediaTypes: ['images'],
      allowsMultipleSelection: !replaceMediaId,
      quality: 0.85,
    });
    if (res.canceled || !res.assets?.length) return;

    const assetsToUse = replaceMediaId ? [res.assets[0]] : res.assets;
    const valid: NewPickedPhoto[] = [];

    for (let i = 0; i < assetsToUse.length; i++) {
      const asset = assetsToUse[i];
      const webFile =
        Platform.OS === 'web' && typeof File !== 'undefined' && (asset as any).file instanceof File
          ? ((asset as any).file as File)
          : undefined;
      const name = asset.fileName || webFile?.name || `photo_${Date.now()}_${i}.jpg`;
      const mimeType = asset.mimeType || webFile?.type || 'image/jpeg';
      const ext = getExt(name, mimeType);
      const size = webFile?.size ?? asset.fileSize;

      if (!ALLOWED_IMAGE_EXT.includes(ext)) {
        setErrorMsg(`Format non supporté pour "${name}" (JPG, JPEG, PNG, WEBP).`);
        return;
      }
      if (size && size > MAX_PHOTO_BYTES) {
        setErrorMsg(`"${name}" dépasse 20 Mo.`);
        return;
      }
      valid.push({
        localId: `${Date.now()}_${i}_${Math.random()}`,
        uri: asset.uri,
        name,
        mimeType,
        size,
        webFile,
      });
    }

    if (replaceMediaId && valid.length > 0) {
      setDeletedMediaIds((prev) => (prev.includes(replaceMediaId) ? prev : [...prev, replaceMediaId]));
      setExistingMedia((prev) => prev.filter((m) => m.id !== replaceMediaId));
    }
    setNewPhotos((prev) => [...prev, ...valid]);
    setErrorMsg(null);
  };

  const handlePickDocuments = async (replaceDoc?: PropertyDocumentItem) => {
    const res = await DocumentPicker.getDocumentAsync({
      type: ['application/pdf', 'image/*'],
      multiple: !replaceDoc,
      copyToCacheDirectory: true,
    });
    if (res.canceled || !res.assets?.length) return;

    const assetsToUse = replaceDoc ? [res.assets[0]] : res.assets;
    const valid: NewPickedDocument[] = [];

    for (let i = 0; i < assetsToUse.length; i++) {
      const file = assetsToUse[i];
      const webFile =
        Platform.OS === 'web' && typeof File !== 'undefined' && (file as any).file instanceof File
          ? ((file as any).file as File)
          : undefined;
      const name = file.name || webFile?.name || `document_${Date.now()}_${i}.pdf`;
      const mimeType = file.mimeType || webFile?.type || 'application/pdf';
      const ext = getExt(name, mimeType);
      const size = webFile?.size ?? file.size;

      if (!ALLOWED_DOC_EXT.includes(ext)) {
        setErrorMsg(`Format non supporté pour "${name}" (PDF, JPG, JPEG, PNG).`);
        return;
      }
      if (size && size > MAX_DOC_BYTES) {
        setErrorMsg(`"${name}" dépasse 12 Mo.`);
        return;
      }
      valid.push({
        localId: `${Date.now()}_${i}_${Math.random()}`,
        uri: file.uri,
        name,
        mimeType,
        size,
        docType: replaceDoc?.document_type || selectedDocType,
        webFile,
      });
    }

    if (replaceDoc && valid.length > 0) {
      setDeletedDocIds((prev) => (prev.includes(replaceDoc.id) ? prev : [...prev, replaceDoc.id]));
      setExistingDocs((prev) => prev.filter((d) => d.id !== replaceDoc.id));
    }
    setNewDocs((prev) => [...prev, ...valid]);
    setErrorMsg(null);
  };

  const handleSave = async () => {
    if (!property) return;
    setErrorMsg(null);

    if (commune.trim().length < 2) {
      setErrorMsg('La commune est obligatoire (au moins 2 caractères).');
      return;
    }
    if (!arrondissement.trim() || !isValidArrondissement(arrondissement)) {
      setErrorMsg('Veuillez renseigner un arrondissement valide.');
      return;
    }
    if (!quartier.trim() || !isValidQuartier(quartier)) {
      setErrorMsg('Veuillez renseigner un quartier valide (au moins une lettre).');
      return;
    }
    const numericPrice = Number(prix);
    if (!Number.isFinite(numericPrice) || numericPrice <= 0) {
      setErrorMsg('Veuillez saisir un prix valide supérieur à 0.');
      return;
    }
    if (transactionType === 'location') {
      if (avanceMois.trim() && !isValidRentalAvanceMonths(avanceMois)) {
        setErrorMsg("L'avance locative doit être comprise entre 1 et 12 mois.");
        return;
      }
      if (rentalDurationMin.trim() && !isPositiveIntegerDigits(rentalDurationMin, false)) {
        setErrorMsg('La durée minimale de location doit être un entier positif.');
        return;
      }
    }

    setSaving(true);
    try {
      const formData = new FormData();
      formData.append('type', propType);
      formData.append('transaction_type', transactionType);
      formData.append('commune', commune.trim());
      formData.append('arrondissement', arrondissement.trim());
      formData.append('quartier', quartier.trim());
      formData.append('location_details', locationDetails.trim());
      formData.append('accessibilite', accessibilite.trim());
      formData.append('eau_courant', eauCourant.trim());
      if (surface.trim() && propType !== 'chambre') {
        formData.append('surface', String(Number(surface)));
      }
      if (propType !== 'parcelle' && nombresChambres.trim()) {
        formData.append('nombres_chambres', nombresChambres.trim());
      }
      if (propType === 'parcelle') {
        formData.append('parcelle_usage', parcelleUsage.trim());
      }
      if (transactionType === 'location') {
        if (avanceMois.trim()) formData.append('avance_mois', avanceMois.trim());
        formData.append('rental_period', rentalPeriod);
        if (rentalDurationMin.trim()) formData.append('rental_duration_min', rentalDurationMin.trim());
        formData.append('rental_conditions', rentalConditions.trim());
      } else {
        formData.append('avance_mois', '0');
      }
      formData.append('prix', String(numericPrice));
      formData.append('is_negotiable', isNegotiable ? '1' : '0');
      formData.append('description', description.trim());

      deletedMediaIds.forEach((id) => formData.append('delete_media_ids[]', String(id)));
      deletedDocIds.forEach((id) => formData.append('delete_document_ids[]', String(id)));

      for (const p of newPhotos) {
        await appendFileToFormData(formData, 'photos[]', p);
      }
      for (let i = 0; i < newDocs.length; i++) {
        await appendFileToFormData(formData, `documents[${i}]`, newDocs[i]);
        formData.append(`document_types[${i}]`, newDocs[i].docType);
      }

      const res = await proprietesApi.update(property.id, formData);
      if (!res.success) {
        const msg = res.errors
          ? Object.values(res.errors).flat().join('\n')
          : res.message || 'Impossible de modifier la publication.';
        setErrorMsg(msg);
        return;
      }

      const updated = (res.data || property) as BackendProperty;
      onSaved(
        updated,
        res.message ||
          (property.status === 'rejected'
            ? 'Publication modifiée et soumise à nouveau pour validation.'
            : 'Publication mise à jour avec succès.')
      );
      onClose();
    } catch (e: any) {
      setErrorMsg(e?.message || 'Erreur réseau lors de la mise à jour.');
    } finally {
      setSaving(false);
    }
  };

  const isRejected = property?.status === 'rejected';

  return (
    <Modal visible={Boolean(property)} transparent animationType="fade" onRequestClose={onClose}>
      <View style={styles.backdrop}>
        <View style={[styles.card, { backgroundColor: theme.cardBackground, borderColor: theme.cardBorder }]}>
          <View style={styles.header}>
            <View style={{ flex: 1 }}>
              <Text style={[styles.title, { color: theme.text }]}>
                {isRejected
                  ? `Modifier et soumettre l'annonce #${property?.id}`
                  : `Modifier l'annonce #${property?.id}`}
              </Text>
              <Text style={{ fontSize: 12, color: theme.textSecondary }}>
                Modifiez les informations, les photos et les documents justificatifs
              </Text>
            </View>
            <Pressable onPress={onClose} style={styles.closeBtn} accessibilityLabel="Fermer">
              <X size={18} color="#0F172A" />
            </Pressable>
          </View>

          {isRejected && property?.motif_rejet ? (
            <View style={styles.rejectBanner}>
              <Text style={styles.rejectBannerText}>Motif du rejet : {property.motif_rejet}</Text>
            </View>
          ) : null}

          {errorMsg ? (
            <View style={styles.errorBanner}>
              <Text style={styles.errorBannerText}>{errorMsg}</Text>
            </View>
          ) : null}

          <ScrollView style={{ maxHeight: 490 }} contentContainerStyle={{ gap: 12, paddingBottom: 8 }}>
            {/* Type & Transaction */}
            <View style={styles.rowWrap}>
              {(['maison', 'parcelle', 'chambre'] as const).map((t) => {
                const active = propType === t;
                return (
                  <Pressable
                    key={t}
                    onPress={() => setPropType(t)}
                    style={[
                      styles.pill,
                      {
                        backgroundColor: active ? theme.primary : theme.backgroundElement,
                        borderColor: active ? theme.primary : theme.cardBorder,
                      },
                    ]}>
                    <Text style={{ color: active ? '#FFFFFF' : theme.text, fontWeight: '700', fontSize: 12 }}>
                      {t.toUpperCase()}
                    </Text>
                  </Pressable>
                );
              })}
              {(['vente', 'location'] as const).map((tr) => {
                const active = transactionType === tr;
                return (
                  <Pressable
                    key={tr}
                    onPress={() => setTransactionType(tr)}
                    style={[
                      styles.pill,
                      {
                        backgroundColor: active ? theme.navy : theme.backgroundElement,
                        borderColor: active ? theme.navy : theme.cardBorder,
                      },
                    ]}>
                    <Text style={{ color: active ? '#FFFFFF' : theme.text, fontWeight: '700', fontSize: 12 }}>
                      {tr === 'vente' ? 'Vente' : 'Location'}
                    </Text>
                  </Pressable>
                );
              })}
            </View>

            {/* Localisation */}
            <Text style={[styles.sectionLabel, { color: theme.text }]}>Localisation &amp; Caractéristiques</Text>
            <TextInput
              style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
              placeholder="Commune *"
              placeholderTextColor={theme.textSecondary}
              value={commune}
              onChangeText={setCommune}
            />
            <TextInput
              style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
              placeholder="Arrondissement (ex: 1er, 12A, Zongo 1) *"
              placeholderTextColor={theme.textSecondary}
              value={arrondissement}
              onChangeText={setArrondissement}
            />
            <TextInput
              style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
              placeholder="Quartier *"
              placeholderTextColor={theme.textSecondary}
              value={quartier}
              onChangeText={setQuartier}
            />
            <TextInput
              style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
              placeholder="Repères précis / détails de localisation"
              placeholderTextColor={theme.textSecondary}
              value={locationDetails}
              onChangeText={setLocationDetails}
            />
            <TextInput
              style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
              placeholder="Accessibilité (bitume, pavés, voie praticable...)"
              placeholderTextColor={theme.textSecondary}
              value={accessibilite}
              onChangeText={setAccessibilite}
            />
            <TextInput
              style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
              placeholder="Eau / Électricité"
              placeholderTextColor={theme.textSecondary}
              value={eauCourant}
              onChangeText={setEauCourant}
            />

            {propType !== 'chambre' && (
              <TextInput
                style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
                placeholder="Surface (m²)"
                placeholderTextColor={theme.textSecondary}
                keyboardType="numeric"
                value={surface}
                onChangeText={setSurface}
              />
            )}
            {propType !== 'parcelle' ? (
              <TextInput
                style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
                placeholder="Nombre de chambres"
                placeholderTextColor={theme.textSecondary}
                keyboardType="numeric"
                value={nombresChambres}
                onChangeText={setNombresChambres}
              />
            ) : (
              <TextInput
                style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
                placeholder="Usage de la parcelle"
                placeholderTextColor={theme.textSecondary}
                value={parcelleUsage}
                onChangeText={setParcelleUsage}
              />
            )}

            <TextInput
              style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
              placeholder="Prix (F CFA) *"
              placeholderTextColor={theme.textSecondary}
              keyboardType="numeric"
              value={prix}
              onChangeText={setPrix}
            />

            {transactionType === 'location' && (
              <>
                <TextInput
                  style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
                  placeholder="Avance locative (1 à 12 mois)"
                  placeholderTextColor={theme.textSecondary}
                  keyboardType="numeric"
                  value={avanceMois}
                  onChangeText={setAvanceMois}
                />
                <View style={styles.rowWrap}>
                  {(['mensuel', 'trimestriel', 'semestriel', 'annuel'] as const).map((p) => {
                    const active = rentalPeriod === p;
                    return (
                      <Pressable
                        key={p}
                        onPress={() => setRentalPeriod(p)}
                        style={[
                          styles.pill,
                          {
                            backgroundColor: active ? theme.primary : theme.backgroundElement,
                            borderColor: active ? theme.primary : theme.cardBorder,
                          },
                        ]}>
                        <Text style={{ color: active ? '#FFFFFF' : theme.text, fontSize: 11, fontWeight: '700' }}>
                          {p}
                        </Text>
                      </Pressable>
                    );
                  })}
                </View>
                <TextInput
                  style={[styles.input, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
                  placeholder="Durée minimale de location (mois)"
                  placeholderTextColor={theme.textSecondary}
                  keyboardType="numeric"
                  value={rentalDurationMin}
                  onChangeText={setRentalDurationMin}
                />
                <TextInput
                  style={[styles.input, styles.textArea, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
                  placeholder="Conditions de location"
                  placeholderTextColor={theme.textSecondary}
                  multiline
                  value={rentalConditions}
                  onChangeText={setRentalConditions}
                />
              </>
            )}

            <TextInput
              style={[styles.input, styles.textArea, { color: theme.text, borderColor: theme.cardBorder, backgroundColor: theme.backgroundElement }]}
              placeholder="Description détaillée du bien"
              placeholderTextColor={theme.textSecondary}
              multiline
              value={description}
              onChangeText={setDescription}
            />

            <View style={styles.switchRow}>
              <Text style={{ color: theme.text, fontWeight: '700' }}>Prix négociable</Text>
              <Switch value={isNegotiable} onValueChange={setIsNegotiable} trackColor={{ true: theme.primary }} />
            </View>

            {/* Photos */}
            <View style={[styles.mediaBox, { borderColor: theme.cardBorder }]}>
              <View style={styles.mediaHeader}>
                <Text style={[styles.sectionLabel, { color: theme.text }]}>
                  Photos ({existingMedia.length + newPhotos.length})
                </Text>
                <Pressable onPress={() => void handlePickPhotos()} style={styles.addFileBtn}>
                  <ImagePlus size={14} color="#008751" />
                  <Text style={styles.addFileBtnText}>Ajouter des photos</Text>
                </Pressable>
              </View>

              <View style={styles.photosGrid}>
                {existingMedia.map((m) => {
                  const uri = resolveStorageUrl(m.media_url, storageBaseUrl);
                  return (
                    <View key={`old-${m.id}`} style={styles.photoCard}>
                      {uri ? <Image source={{ uri }} style={styles.photoThumb} contentFit="cover" /> : null}
                      <View style={styles.photoActions}>
                        <Pressable
                          onPress={() => void handlePickPhotos(m.id)}
                          style={styles.miniActionBtn}
                          accessibilityLabel="Remplacer cette photo">
                          <RefreshCw size={12} color="#008751" />
                        </Pressable>
                        <Pressable
                          onPress={() => {
                            setDeletedMediaIds((prev) => [...prev, m.id]);
                            setExistingMedia((prev) => prev.filter((item) => item.id !== m.id));
                          }}
                          style={[styles.miniActionBtn, { backgroundColor: '#FEE2E2' }]}
                          accessibilityLabel="Supprimer cette photo">
                          <Trash2 size={12} color="#DC2626" />
                        </Pressable>
                      </View>
                    </View>
                  );
                })}

                {newPhotos.map((p) => (
                  <View key={p.localId} style={[styles.photoCard, { borderColor: '#008751', borderWidth: 1.5 }]}>
                    <Image source={{ uri: p.uri }} style={styles.photoThumb} contentFit="cover" />
                    <View style={styles.newTag}>
                      <Text style={styles.newTagText}>Nouvelle</Text>
                    </View>
                    <View style={styles.photoActions}>
                      <Pressable
                        onPress={() => setNewPhotos((prev) => prev.filter((x) => x.localId !== p.localId))}
                        style={[styles.miniActionBtn, { backgroundColor: '#FEE2E2' }]}
                        accessibilityLabel="Retirer cette nouvelle photo">
                        <X size={12} color="#DC2626" />
                      </Pressable>
                    </View>
                  </View>
                ))}
              </View>
            </View>

            {/* Documents */}
            <View style={[styles.mediaBox, { borderColor: theme.cardBorder }]}>
              <View style={styles.mediaHeader}>
                <Text style={[styles.sectionLabel, { color: theme.text }]}>
                  Documents justificatifs ({existingDocs.length + newDocs.length})
                </Text>
                <Pressable onPress={() => void handlePickDocuments()} style={styles.addFileBtn}>
                  <FilePlus2 size={14} color="#008751" />
                  <Text style={styles.addFileBtnText}>Ajouter un document</Text>
                </Pressable>
              </View>

              <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 6 }}>
                {DOC_TYPES.map((dt) => {
                  const active = selectedDocType === dt.key;
                  return (
                    <Pressable
                      key={dt.key}
                      onPress={() => setSelectedDocType(dt.key)}
                      style={[
                        styles.pill,
                        {
                          backgroundColor: active ? theme.navy : theme.backgroundElement,
                          borderColor: active ? theme.navy : theme.cardBorder,
                        },
                      ]}>
                      <Text style={{ color: active ? '#FFFFFF' : theme.text, fontSize: 11, fontWeight: '700' }}>
                        {dt.label}
                      </Text>
                    </Pressable>
                  );
                })}
              </ScrollView>

              {existingDocs.map((doc) => (
                <View key={`doc-${doc.id}`} style={[styles.docRow, { borderColor: theme.cardBorder }]}>
                  <View style={{ flex: 1 }}>
                    <Text style={{ color: theme.text, fontSize: 12, fontWeight: '700' }} numberOfLines={1}>
                      {doc.document_label || doc.document_type || 'Document'}
                    </Text>
                    <Text style={{ color: theme.textSecondary, fontSize: 11 }} numberOfLines={1}>
                      {doc.original_name || doc.nom || `Document #${doc.id}`}
                    </Text>
                  </View>
                  <View style={{ flexDirection: 'row', gap: 6 }}>
                    <Pressable
                      onPress={async () => {
                        const r = await propertyDocumentsApi.openSecureDocument(property!.id, doc.id, {
                          inline: true,
                          fileName: doc.original_name || doc.nom,
                        });
                        if (!r.success) showMessage('Erreur', r.message || 'Impossible d’ouvrir le document.');
                      }}
                      style={[styles.miniActionBtn, { backgroundColor: '#EFF6FF' }]}
                      accessibilityLabel="Consulter le document">
                      <Eye size={13} color="#2563EB" />
                    </Pressable>
                    <Pressable
                      onPress={() => void handlePickDocuments(doc)}
                      style={[styles.miniActionBtn, { backgroundColor: '#ECFDF5' }]}
                      accessibilityLabel="Remplacer le document">
                      <RefreshCw size={13} color="#008751" />
                    </Pressable>
                    <Pressable
                      onPress={() => {
                        setDeletedDocIds((prev) => [...prev, doc.id]);
                        setExistingDocs((prev) => prev.filter((d) => d.id !== doc.id));
                      }}
                      style={[styles.miniActionBtn, { backgroundColor: '#FEE2E2' }]}
                      accessibilityLabel="Supprimer le document">
                      <Trash2 size={13} color="#DC2626" />
                    </Pressable>
                  </View>
                </View>
              ))}

              {newDocs.map((d) => (
                <View key={d.localId} style={[styles.docRow, { borderColor: '#008751', backgroundColor: '#F0FDF4' }]}>
                  <View style={{ flex: 1 }}>
                    <Text style={{ color: '#065F46', fontSize: 12, fontWeight: '700' }} numberOfLines={1}>
                      [Nouveau] {d.docType}
                    </Text>
                    <Text style={{ color: '#047857', fontSize: 11 }} numberOfLines={1}>
                      {d.name}
                    </Text>
                  </View>
                  <Pressable
                    onPress={() => setNewDocs((prev) => prev.filter((x) => x.localId !== d.localId))}
                    style={[styles.miniActionBtn, { backgroundColor: '#FEE2E2' }]}
                    accessibilityLabel="Retirer ce nouveau document">
                    <X size={13} color="#DC2626" />
                  </Pressable>
                </View>
              ))}
            </View>
          </ScrollView>

          <View style={styles.footer}>
            <Pressable onPress={onClose} style={styles.cancelBtn}>
              <Text style={{ color: '#475569', fontWeight: '700' }}>Annuler</Text>
            </Pressable>
            <Pressable
              onPress={() => void handleSave()}
              disabled={saving}
              style={[styles.saveBtn, { backgroundColor: theme.primary, opacity: saving ? 0.7 : 1 }]}>
              {saving ? (
                <ActivityIndicator size="small" color="#FFFFFF" />
              ) : (
                <Text style={styles.saveBtnText}>
                  {isRejected ? 'Enregistrer et soumettre à nouveau' : 'Enregistrer les modifications'}
                </Text>
              )}
            </Pressable>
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
    maxWidth: 620,
    borderRadius: 18,
    borderWidth: 1,
    padding: 18,
    gap: 12,
  },
  header: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  title: { fontSize: 17, fontWeight: '800' },
  closeBtn: {
    width: 34,
    height: 34,
    borderRadius: 17,
    backgroundColor: '#F1F5F9',
    alignItems: 'center',
    justifyContent: 'center',
  },
  rejectBanner: {
    backgroundColor: '#FEF2F2',
    borderWidth: 1,
    borderColor: '#FECACA',
    borderRadius: 10,
    padding: 10,
  },
  rejectBannerText: { color: '#991B1B', fontSize: 12, fontWeight: '700' },
  errorBanner: {
    backgroundColor: '#FEF2F2',
    borderWidth: 1,
    borderColor: '#DC2626',
    borderRadius: 10,
    padding: 10,
  },
  errorBannerText: { color: '#B91C1C', fontSize: 12, fontWeight: '700' },
  sectionLabel: { fontSize: 13, fontWeight: '800' },
  rowWrap: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  pill: { paddingHorizontal: 12, paddingVertical: 7, borderRadius: 999, borderWidth: 1 },
  input: { borderWidth: 1, borderRadius: 10, paddingHorizontal: 12, paddingVertical: 9, fontSize: 13 },
  textArea: { minHeight: 74, textAlignVertical: 'top' },
  switchRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingVertical: 4 },
  mediaBox: { borderWidth: 1, borderRadius: 12, padding: 12, gap: 10 },
  mediaHeader: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 8 },
  addFileBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    backgroundColor: '#ECFDF5',
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 8,
  },
  addFileBtnText: { color: '#008751', fontSize: 12, fontWeight: '700' },
  photosGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
  photoCard: { width: 88, borderRadius: 10, overflow: 'hidden', backgroundColor: '#F1F5F9', position: 'relative' },
  photoThumb: { width: 88, height: 74 },
  photoActions: { flexDirection: 'row', justifyContent: 'space-between', padding: 4, gap: 4 },
  miniActionBtn: {
    width: 26,
    height: 26,
    borderRadius: 7,
    backgroundColor: '#ECFDF5',
    alignItems: 'center',
    justifyContent: 'center',
  },
  newTag: {
    position: 'absolute',
    top: 4,
    left: 4,
    backgroundColor: '#008751',
    paddingHorizontal: 5,
    paddingVertical: 1,
    borderRadius: 4,
  },
  newTagText: { color: '#FFFFFF', fontSize: 9, fontWeight: '800' },
  docRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    borderWidth: 1,
    borderRadius: 10,
    padding: 8,
  },
  footer: {
    flexDirection: 'row',
    justifyContent: 'flex-end',
    alignItems: 'center',
    gap: 10,
    borderTopWidth: 1,
    borderTopColor: '#E2E8F0',
    paddingTop: 10,
  },
  cancelBtn: { paddingHorizontal: 14, paddingVertical: 10 },
  saveBtn: { paddingHorizontal: 16, paddingVertical: 11, borderRadius: 10 },
  saveBtnText: { color: '#FFFFFF', fontSize: 13, fontWeight: '800' },
});
