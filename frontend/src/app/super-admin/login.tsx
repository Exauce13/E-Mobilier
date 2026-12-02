import { router } from 'expo-router';
import {
  AlertTriangle,
  ArrowLeft,
  Eye,
  EyeOff,
  KeyRound,
  Lock,
  Mail,
  Phone,
  ShieldAlert,
  ShieldCheck,
} from 'lucide-react-native';
import React, { useEffect, useState } from 'react';
import {
  ActivityIndicator,
  KeyboardAvoidingView,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { useAuth } from '@/context/auth-context';
import { useResponsive } from '@/hooks/use-responsive';

const ADMIN_PALETTE = {
  bg: '#090F1D',
  card: '#111A2E',
  cardBorder: '#1E2D4A',
  inputBg: '#0C1424',
  inputBorder: '#26385B',
  text: '#F8FAFC',
  muted: '#94A3B8',
  accent: '#10B981',
  accentDark: '#059669',
  gold: '#F59E0B',
  dangerBg: 'rgba(239, 68, 68, 0.14)',
  dangerBorder: 'rgba(239, 68, 68, 0.45)',
  dangerText: '#FCA5A5',
  successBg: 'rgba(16, 185, 129, 0.14)',
  successBorder: 'rgba(16, 185, 129, 0.45)',
  successText: '#6EE7B7',
};

export default function SuperAdminLoginScreen() {
  const { isSmallMobile, isMobile } = useResponsive();
  const {
    user,
    isAuthenticated,
    isLoading,
    isSuperAdmin,
    getDashboardRoute,
    superAdminLogin,
    verifySuperAdminTwoFactorOtp,
    resendSuperAdminTwoFactorOtp,
  } = useAuth();

  const [loginMode, setLoginMode] = useState<'email' | 'phone'>('email');
  const [identifier, setIdentifier] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [loading, setLoading] = useState(false);
  const [resending, setResending] = useState(false);
  const [message, setMessage] = useState<{ text: string; type: 'success' | 'error' } | null>(null);

  // Double authentification obligatoire Super Admin (2FA OTP)
  const [step, setStep] = useState<'credentials' | 'otp'>('credentials');
  const [twoFactorToken, setTwoFactorToken] = useState('');
  const [otpCode, setOtpCode] = useState('');
  const [destinationMasked, setDestinationMasked] = useState('');
  const [testOtpCode, setTestOtpCode] = useState<string | undefined>();
  const [adminRole, setAdminRole] = useState<string | undefined>();

  // Rediriger automatiquement un Super Admin déjà connecté vers son tableau de bord
  useEffect(() => {
    if (!isLoading && isAuthenticated && isSuperAdmin) {
      router.replace('/super-admin/dashboard' as any);
    }
  }, [isLoading, isAuthenticated, isSuperAdmin]);

  if (isLoading) {
    return (
      <SafeAreaView style={styles.container}>
        <View style={styles.centerBox}>
          <ActivityIndicator size="large" color={ADMIN_PALETTE.accent} />
          <Text style={styles.loadingText}>Vérification de la session Super Admin...</Text>
        </View>
      </SafeAreaView>
    );
  }

  // Empêcher un utilisateur classique déjà connecté d'utiliser la porte Super Admin
  if (isAuthenticated && !isSuperAdmin) {
    const targetRoute = getDashboardRoute();
    return (
      <SafeAreaView style={styles.container}>
        <View style={styles.centerBox}>
          <View style={styles.deniedCard}>
            <View style={styles.deniedIconWrap}>
              <ShieldAlert size={30} color="#F87171" strokeWidth={2.2} />
            </View>
            <Text style={styles.deniedTitle}>Accès strictement refusé</Text>
            <Text style={styles.deniedDesc}>
              Vous êtes actuellement connecté en tant que{' '}
              <Text style={{ fontWeight: '800', color: ADMIN_PALETTE.text }}>
                {user?.primary_role || user?.roles?.[0] || 'Utilisateur'}
              </Text>
              . Ce portail est exclusivement réservé au Super Administrateur.
            </Text>
            <Pressable
              onPress={() => router.replace(targetRoute as any)}
              style={({ pressed }) => [
                styles.primaryBtn,
                pressed && { opacity: 0.9 },
              ]}>
              <Text style={styles.primaryBtnText}>Retourner vers mon espace</Text>
            </Pressable>
          </View>
        </View>
      </SafeAreaView>
    );
  }

  const handleSubmitCredentials = async () => {
    setMessage(null);
    const cleanedId = identifier.trim();
    if (!cleanedId) {
      setMessage({
        text:
          loginMode === 'email'
            ? 'Veuillez saisir votre adresse e-mail Super Administrateur.'
            : 'Veuillez saisir votre numéro de téléphone béninois (ex: 0197001122).',
        type: 'error',
      });
      return;
    }
    if (!password.trim()) {
      setMessage({ text: 'Veuillez saisir votre mot de passe.', type: 'error' });
      return;
    }

    setLoading(true);
    try {
      const res = await superAdminLogin(cleanedId, password);
      if (!res.success) {
        setMessage({
          text: res.message || 'Accès refusé. Vérifiez vos identifiants Super Administrateur.',
          type: 'error',
        });
        return;
      }

      if (res.requiresTwoFactor) {
        setTwoFactorToken(res.twoFactorToken || '');
        setDestinationMasked(res.destinationMasquee || '');
        setTestOtpCode(res.testOtpCode);
        setAdminRole(res.role);
        setStep('otp');
        setMessage({
          text: res.message || 'Double authentification requise. Saisissez le code OTP reçu.',
          type: 'success',
        });
        return;
      }

      router.replace((res.redirectTo || '/super-admin/dashboard') as any);
    } catch {
      setMessage({
        text: 'Erreur de communication avec le serveur d’authentification.',
        type: 'error',
      });
    } finally {
      setLoading(false);
    }
  };

  const handleVerifyOtp = async () => {
    setMessage(null);
    const cleanedOtp = otpCode.trim();
    if (cleanedOtp.length !== 6) {
      setMessage({ text: 'Veuillez saisir le code OTP à 6 chiffres.', type: 'error' });
      return;
    }

    setLoading(true);
    try {
      const res = await verifySuperAdminTwoFactorOtp(twoFactorToken, cleanedOtp);
      if (!res.success) {
        setMessage({
          text: res.message || 'Code OTP invalide ou expiré.',
          type: 'error',
        });
        return;
      }

      setMessage({ text: 'Authentification Super Administrateur validée.', type: 'success' });
      router.replace((res.redirectTo || '/super-admin/dashboard') as any);
    } catch {
      setMessage({ text: 'Erreur lors de la validation du code OTP.', type: 'error' });
    } finally {
      setLoading(false);
    }
  };

  const handleResendOtp = async () => {
    if (!twoFactorToken || resending) return;
    setResending(true);
    setMessage(null);
    try {
      const res = await resendSuperAdminTwoFactorOtp(twoFactorToken);
      if (res.success) {
        if (res.twoFactorToken) setTwoFactorToken(res.twoFactorToken);
        if (res.testOtpCode) setTestOtpCode(res.testOtpCode);
        setMessage({
          text: res.message || 'Un nouveau code de sécurité OTP a été envoyé.',
          type: 'success',
        });
      } else {
        setMessage({
          text: res.message || 'Impossible de renvoyer le code OTP.',
          type: 'error',
        });
      }
    } catch {
      setMessage({ text: 'Erreur réseau lors du renvoi du code OTP.', type: 'error' });
    } finally {
      setResending(false);
    }
  };

  return (
    <SafeAreaView edges={['top', 'bottom']} style={styles.container}>
      <KeyboardAvoidingView
        behavior={Platform.OS === 'ios' ? 'padding' : undefined}
        style={{ flex: 1 }}>
        <ScrollView
          contentContainerStyle={[
            styles.scrollContent,
            isSmallMobile && { paddingHorizontal: 14, paddingVertical: 18 },
            !isMobile && styles.scrollContentDesktop,
          ]}
          keyboardShouldPersistTaps="handled"
          showsVerticalScrollIndicator={false}>
          <View style={[styles.card, !isMobile && styles.cardDesktop]}>
            {/* Security Badge Header */}
            <View style={styles.badgeRow}>
              <View style={styles.securityPill}>
                <ShieldCheck size={14} color={ADMIN_PALETTE.accent} strokeWidth={2.4} />
                <Text style={styles.securityPillText}>PORTAIL SUPER ADMINISTRATEUR</Text>
              </View>
            </View>

            {/* Brand Emblem */}
            <View style={styles.brandBlock}>
              <View style={styles.logoRing}>
                <Lock size={26} color={ADMIN_PALETTE.accent} strokeWidth={2.2} />
              </View>
              <Text style={styles.brandName}>E-Mobilier Console</Text>
              <Text style={styles.screenTitle}>
                {step === 'otp' ? 'Validation 2FA obligatoire' : 'Connexion sécurisée'}
              </Text>
              <Text style={styles.screenSubtitle}>
                {step === 'otp'
                  ? `${adminRole || 'Super Administrateur'} • Vérification à double facteur`
                  : 'Accès strictement réservé à la direction et à la gouvernance système.'}
              </Text>
            </View>

            {/* Feedback Banner */}
            {message && (
              <View
                style={[
                  styles.feedbackBox,
                  {
                    backgroundColor:
                      message.type === 'success'
                        ? ADMIN_PALETTE.successBg
                        : ADMIN_PALETTE.dangerBg,
                    borderColor:
                      message.type === 'success'
                        ? ADMIN_PALETTE.successBorder
                        : ADMIN_PALETTE.dangerBorder,
                  },
                ]}>
                <Text
                  style={[
                    styles.feedbackText,
                    {
                      color:
                        message.type === 'success'
                          ? ADMIN_PALETTE.successText
                          : ADMIN_PALETTE.dangerText,
                    },
                  ]}>
                  {message.text}
                </Text>
              </View>
            )}

            {step === 'otp' ? (
              <View style={styles.formSection}>
                <View style={styles.otpHintCard}>
                  <ShieldCheck size={20} color={ADMIN_PALETTE.accent} strokeWidth={2.2} />
                  <Text style={styles.otpHintText}>
                    Code OTP à 6 chiffres envoyé vers{' '}
                    <Text style={{ color: ADMIN_PALETTE.text, fontWeight: '700' }}>
                      {destinationMasked || 'votre canal officiel'}
                    </Text>
                    . Validité : 5 minutes.
                  </Text>
                </View>

                {testOtpCode && (
                  <Pressable
                    onPress={() => setOtpCode(testOtpCode)}
                    style={styles.testOtpBanner}>
                    <Text style={styles.testOtpText}>
                      Code de test local : <Text style={{ fontWeight: '900' }}>{testOtpCode}</Text>{' '}
                      (cliquer pour remplir)
                    </Text>
                  </Pressable>
                )}

                <Text style={styles.label}>Code OTP à 6 chiffres</Text>
                <View style={styles.inputRow}>
                  <KeyRound size={18} color={ADMIN_PALETTE.muted} strokeWidth={2} />
                  <TextInput
                    style={styles.otpInput}
                    placeholder="000000"
                    placeholderTextColor="#475569"
                    keyboardType="numeric"
                    maxLength={6}
                    value={otpCode}
                    onChangeText={setOtpCode}
                    autoFocus
                    onSubmitEditing={handleVerifyOtp}
                  />
                </View>

                <Pressable
                  onPress={handleVerifyOtp}
                  disabled={loading}
                  style={({ pressed }) => [
                    styles.primaryBtn,
                    pressed && { opacity: 0.9 },
                  ]}>
                  {loading ? (
                    <ActivityIndicator color="#052E16" />
                  ) : (
                    <Text style={styles.primaryBtnText}>Accéder au tableau de bord</Text>
                  )}
                </Pressable>

                <Pressable
                  onPress={handleResendOtp}
                  disabled={resending || loading}
                  style={styles.secondaryBtn}>
                  <Text style={styles.secondaryBtnText}>
                    {resending ? 'Renvoi en cours...' : 'Renvoyer un nouveau code OTP'}
                  </Text>
                </Pressable>

                <Pressable
                  onPress={() => {
                    setStep('credentials');
                    setOtpCode('');
                    setMessage(null);
                  }}
                  style={styles.linkBtn}>
                  <Text style={styles.linkBtnText}>← Modifier les identifiants</Text>
                </Pressable>
              </View>
            ) : (
              <View style={styles.formSection}>
                {/* Mode switcher Email / Phone */}
                <View style={styles.modeSwitchRow}>
                  <Pressable
                    onPress={() => setLoginMode('email')}
                    style={[
                      styles.modePill,
                      loginMode === 'email' && styles.modePillActive,
                    ]}>
                    <Mail
                      size={14}
                      color={loginMode === 'email' ? '#052E16' : ADMIN_PALETTE.muted}
                    />
                    <Text
                      style={[
                        styles.modePillText,
                        loginMode === 'email' && styles.modePillTextActive,
                      ]}>
                      Adresse e-mail
                    </Text>
                  </Pressable>
                  <Pressable
                    onPress={() => setLoginMode('phone')}
                    style={[
                      styles.modePill,
                      loginMode === 'phone' && styles.modePillActive,
                    ]}>
                    <Phone
                      size={14}
                      color={loginMode === 'phone' ? '#052E16' : ADMIN_PALETTE.muted}
                    />
                    <Text
                      style={[
                        styles.modePillText,
                        loginMode === 'phone' && styles.modePillTextActive,
                      ]}>
                      Téléphone
                    </Text>
                  </Pressable>
                </View>

                <Text style={styles.label}>
                  {loginMode === 'email' ? 'E-mail Super Administrateur' : 'Numéro de téléphone'}
                </Text>
                <View style={styles.inputRow}>
                  {loginMode === 'email' ? (
                    <Mail size={18} color={ADMIN_PALETTE.muted} strokeWidth={2} />
                  ) : (
                    <Phone size={18} color={ADMIN_PALETTE.muted} strokeWidth={2} />
                  )}
                  <TextInput
                    style={styles.input}
                    placeholder={
                      loginMode === 'email'
                        ? 'superadmin@e-mobilier.bj'
                        : '0197001122'
                    }
                    placeholderTextColor="#475569"
                    value={identifier}
                    onChangeText={setIdentifier}
                    autoCapitalize="none"
                    keyboardType={loginMode === 'email' ? 'email-address' : 'phone-pad'}
                    returnKeyType="next"
                  />
                </View>

                <Text style={[styles.label, { marginTop: 14 }]}>Mot de passe</Text>
                <View style={styles.inputRow}>
                  <Lock size={18} color={ADMIN_PALETTE.muted} strokeWidth={2} />
                  <TextInput
                    style={styles.input}
                    placeholder="••••••••••••"
                    placeholderTextColor="#475569"
                    secureTextEntry={!showPassword}
                    value={password}
                    onChangeText={setPassword}
                    autoCapitalize="none"
                    returnKeyType="done"
                    onSubmitEditing={handleSubmitCredentials}
                  />
                  <Pressable
                    onPress={() => setShowPassword((prev) => !prev)}
                    hitSlop={10}>
                    {showPassword ? (
                      <EyeOff size={18} color={ADMIN_PALETTE.muted} />
                    ) : (
                      <Eye size={18} color={ADMIN_PALETTE.muted} />
                    )}
                  </Pressable>
                </View>

                <Pressable
                  onPress={handleSubmitCredentials}
                  disabled={loading}
                  style={({ pressed }) => [
                    styles.primaryBtn,
                    { marginTop: 22 },
                    pressed && { opacity: 0.9 },
                  ]}>
                  {loading ? (
                    <ActivityIndicator color="#052E16" />
                  ) : (
                    <Text style={styles.primaryBtnText}>Continuer vers la vérification 2FA</Text>
                  )}
                </Pressable>

                <View style={styles.securityNotice}>
                  <AlertTriangle size={15} color={ADMIN_PALETTE.gold} strokeWidth={2.2} />
                  <Text style={styles.securityNoticeText}>
                    Espace surveillé et protégé contre les tentatives répétées. Les autres comptes
                    (Secrétaire, Chef de zone, Agent, Client) doivent se connecter sur{' '}
                    <Text style={{ color: ADMIN_PALETTE.text, fontWeight: '700' }}>/login</Text>.
                  </Text>
                </View>

                <Pressable
                  onPress={() => router.replace('/login' as any)}
                  style={styles.backToRegularRow}>
                  <ArrowLeft size={15} color={ADMIN_PALETTE.muted} />
                  <Text style={styles.backToRegularText}>
                    Accéder à la connexion utilisateurs classiques
                  </Text>
                </Pressable>
              </View>
            )}
          </View>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: ADMIN_PALETTE.bg,
  },
  centerBox: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    padding: 24,
    gap: 14,
  },
  loadingText: {
    color: ADMIN_PALETTE.muted,
    fontSize: 14,
    fontWeight: '600',
  },
  scrollContent: {
    flexGrow: 1,
    justifyContent: 'center',
    paddingHorizontal: 18,
    paddingVertical: 28,
  },
  scrollContentDesktop: {
    alignItems: 'center',
  },
  card: {
    width: '100%',
    backgroundColor: ADMIN_PALETTE.card,
    borderColor: ADMIN_PALETTE.cardBorder,
    borderWidth: 1,
    borderRadius: 22,
    padding: 24,
  },
  cardDesktop: {
    maxWidth: 460,
    padding: 32,
  },
  badgeRow: {
    alignItems: 'center',
    marginBottom: 18,
  },
  securityPill: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    paddingHorizontal: 12,
    paddingVertical: 6,
    borderRadius: 999,
    backgroundColor: 'rgba(16, 185, 129, 0.12)',
    borderWidth: 1,
    borderColor: 'rgba(16, 185, 129, 0.35)',
  },
  securityPillText: {
    color: ADMIN_PALETTE.accent,
    fontSize: 11,
    fontWeight: '800',
    letterSpacing: 0.9,
  },
  brandBlock: {
    alignItems: 'center',
    marginBottom: 22,
    gap: 6,
  },
  logoRing: {
    width: 58,
    height: 58,
    borderRadius: 18,
    backgroundColor: 'rgba(16, 185, 129, 0.12)',
    borderWidth: 1,
    borderColor: 'rgba(16, 185, 129, 0.35)',
    alignItems: 'center',
    justifyContent: 'center',
    marginBottom: 6,
  },
  brandName: {
    color: ADMIN_PALETTE.accent,
    fontSize: 13,
    fontWeight: '800',
    letterSpacing: 0.6,
    textTransform: 'uppercase',
  },
  screenTitle: {
    color: ADMIN_PALETTE.text,
    fontSize: 24,
    fontWeight: '900',
    textAlign: 'center',
  },
  screenSubtitle: {
    color: ADMIN_PALETTE.muted,
    fontSize: 13,
    textAlign: 'center',
    lineHeight: 19,
  },
  feedbackBox: {
    borderRadius: 12,
    borderWidth: 1,
    padding: 12,
    marginBottom: 16,
  },
  feedbackText: {
    fontSize: 13,
    fontWeight: '600',
    lineHeight: 18,
  },
  formSection: {
    width: '100%',
  },
  modeSwitchRow: {
    flexDirection: 'row',
    gap: 8,
    marginBottom: 16,
    backgroundColor: ADMIN_PALETTE.inputBg,
    padding: 4,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: ADMIN_PALETTE.cardBorder,
  },
  modePill: {
    flex: 1,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
    paddingVertical: 9,
    borderRadius: 9,
  },
  modePillActive: {
    backgroundColor: ADMIN_PALETTE.accent,
  },
  modePillText: {
    color: ADMIN_PALETTE.muted,
    fontSize: 13,
    fontWeight: '700',
  },
  modePillTextActive: {
    color: '#052E16',
    fontWeight: '800',
  },
  label: {
    color: '#CBD5E1',
    fontSize: 13,
    fontWeight: '700',
    marginBottom: 7,
  },
  inputRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    backgroundColor: ADMIN_PALETTE.inputBg,
    borderColor: ADMIN_PALETTE.inputBorder,
    borderWidth: 1,
    borderRadius: 12,
    paddingHorizontal: 14,
    height: 50,
  },
  input: {
    flex: 1,
    color: ADMIN_PALETTE.text,
    fontSize: 15,
  },
  otpInput: {
    flex: 1,
    color: ADMIN_PALETTE.text,
    fontSize: 22,
    fontWeight: '800',
    letterSpacing: 8,
    textAlign: 'center',
  },
  otpHintCard: {
    flexDirection: 'row',
    gap: 10,
    alignItems: 'flex-start',
    backgroundColor: ADMIN_PALETTE.inputBg,
    borderWidth: 1,
    borderColor: ADMIN_PALETTE.cardBorder,
    borderRadius: 12,
    padding: 12,
    marginBottom: 14,
  },
  otpHintText: {
    flex: 1,
    color: ADMIN_PALETTE.muted,
    fontSize: 13,
    lineHeight: 19,
  },
  testOtpBanner: {
    backgroundColor: 'rgba(245, 158, 11, 0.14)',
    borderColor: 'rgba(245, 158, 11, 0.45)',
    borderWidth: 1,
    borderRadius: 10,
    padding: 10,
    marginBottom: 14,
  },
  testOtpText: {
    color: '#FDE68A',
    fontSize: 12,
    textAlign: 'center',
  },
  primaryBtn: {
    backgroundColor: ADMIN_PALETTE.accent,
    height: 50,
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
    marginTop: 18,
  },
  primaryBtnText: {
    color: '#052E16',
    fontSize: 15,
    fontWeight: '900',
  },
  secondaryBtn: {
    height: 44,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: ADMIN_PALETTE.inputBorder,
    alignItems: 'center',
    justifyContent: 'center',
    marginTop: 10,
  },
  secondaryBtnText: {
    color: '#CBD5E1',
    fontSize: 13,
    fontWeight: '700',
  },
  linkBtn: {
    alignItems: 'center',
    paddingVertical: 12,
  },
  linkBtnText: {
    color: ADMIN_PALETTE.muted,
    fontSize: 13,
    fontWeight: '600',
  },
  securityNotice: {
    flexDirection: 'row',
    gap: 9,
    alignItems: 'flex-start',
    backgroundColor: 'rgba(245, 158, 11, 0.08)',
    borderWidth: 1,
    borderColor: 'rgba(245, 158, 11, 0.25)',
    borderRadius: 12,
    padding: 12,
    marginTop: 18,
  },
  securityNoticeText: {
    flex: 1,
    color: ADMIN_PALETTE.muted,
    fontSize: 12,
    lineHeight: 17,
  },
  backToRegularRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
    marginTop: 18,
    paddingVertical: 6,
  },
  backToRegularText: {
    color: ADMIN_PALETTE.muted,
    fontSize: 13,
    fontWeight: '600',
  },
  deniedCard: {
    width: '100%',
    maxWidth: 440,
    backgroundColor: ADMIN_PALETTE.card,
    borderColor: ADMIN_PALETTE.dangerBorder,
    borderWidth: 1,
    borderRadius: 20,
    padding: 26,
    alignItems: 'center',
    gap: 12,
  },
  deniedIconWrap: {
    width: 60,
    height: 60,
    borderRadius: 18,
    backgroundColor: ADMIN_PALETTE.dangerBg,
    alignItems: 'center',
    justifyContent: 'center',
  },
  deniedTitle: {
    color: ADMIN_PALETTE.text,
    fontSize: 20,
    fontWeight: '900',
    textAlign: 'center',
  },
  deniedDesc: {
    color: ADMIN_PALETTE.muted,
    fontSize: 13,
    lineHeight: 20,
    textAlign: 'center',
  },
});
