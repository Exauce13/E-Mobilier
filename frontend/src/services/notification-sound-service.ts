import AsyncStorage from '@react-native-async-storage/async-storage';
import { Platform } from 'react-native';

export interface NotificationSoundPreferences {
  enabled: boolean;
  volume: number; // 0.0 -> 1.0
}

const DEFAULT_PREFS: NotificationSoundPreferences = {
  enabled: true,
  volume: 0.75,
};

const STORAGE_KEY_PREFIX = 'emobilier_notif_sound_prefs_';
const PUBLIC_AUDIO_PATH = '/sounds/08-valise.mp3';

// Extrait musical reconnaissable (intro marimba/percussions de "08 Valise.mp3" : 4,2 secondes)
const EXCERPT_START_SECONDS = 0;
const EXCERPT_DURATION_MS = 4200;
const MIN_COOLDOWN_MS = 3500;

type Listener = () => void;

class NotificationSoundServiceClass {
  private audio: HTMLAudioElement | null = null;
  private isPlaying = false;
  private isBlockedByBrowser = false;
  private isUnlocked = false;
  private stopTimer: ReturnType<typeof setTimeout> | null = null;
  private lastPlayedAt = 0;
  private currentUserId: string = 'guest';
  private preferences: NotificationSoundPreferences = { ...DEFAULT_PREFS };
  private seenNotificationIds = new Set<string>();
  private listeners = new Set<Listener>();
  private interactionListenersBound = false;

  constructor() {
    this.bindUserInteractionUnlock();
  }

  private getStorageKey(userId: string): string {
    return `${STORAGE_KEY_PREFIX}${userId}`;
  }

  private notifyListeners(): void {
    this.listeners.forEach((cb) => {
      try {
        cb();
      } catch {
        // Ignorer les erreurs de listener UI
      }
    });
  }

  public subscribe(listener: Listener): () => void {
    this.listeners.add(listener);
    return () => {
      this.listeners.delete(listener);
    };
  }

  private resolveAudioSource(): string {
    if (Platform.OS === 'web') {
      return PUBLIC_AUDIO_PATH;
    }
    return PUBLIC_AUDIO_PATH;
  }

  private ensureAudioInstance(): HTMLAudioElement | null {
    if (Platform.OS !== 'web' || typeof window === 'undefined' || typeof Audio === 'undefined') {
      return null;
    }

    if (!this.audio) {
      const audio = new Audio(this.resolveAudioSource());
      audio.preload = 'auto';
      audio.volume = this.preferences.volume;
      audio.addEventListener('ended', () => {
        this.clearStopTimer();
        this.isPlaying = false;
        this.notifyListeners();
      });
      audio.addEventListener('error', () => {
        this.clearStopTimer();
        this.isPlaying = false;
        this.notifyListeners();
      });
      this.audio = audio;
    }

    return this.audio;
  }

  private bindUserInteractionUnlock(): void {
    if (
      this.interactionListenersBound ||
      Platform.OS !== 'web' ||
      typeof window === 'undefined'
    ) {
      return;
    }
    this.interactionListenersBound = true;

    const handleFirstInteraction = () => {
      if (this.isUnlocked) return;
      void this.unlockAudio();
    };

    window.addEventListener('pointerdown', handleFirstInteraction, { passive: true });
    window.addEventListener('keydown', handleFirstInteraction, { passive: true });
    window.addEventListener('touchstart', handleFirstInteraction, { passive: true });
  }

  /**
   * Débloque la lecture audio auprès du navigateur lors de la première interaction utilisateur.
   */
  public async unlockAudio(): Promise<boolean> {
    const audio = this.ensureAudioInstance();
    if (!audio) return false;
    if (this.isUnlocked) return true;

    try {
      const prevMuted = audio.muted;
      audio.muted = true;
      audio.currentTime = EXCERPT_START_SECONDS;
      const playPromise = audio.play();
      if (playPromise && typeof playPromise.then === 'function') {
        await playPromise;
      }
      audio.pause();
      audio.currentTime = EXCERPT_START_SECONDS;
      audio.muted = prevMuted;
      this.isUnlocked = true;
      this.isBlockedByBrowser = false;
      this.notifyListeners();
      return true;
    } catch {
      this.isBlockedByBrowser = true;
      this.notifyListeners();
      return false;
    }
  }

  /**
   * Charge les préférences audio propres à l'utilisateur connecté.
   */
  public async setCurrentUser(userId: number | string | null | undefined): Promise<void> {
    const nextId = userId !== null && userId !== undefined ? String(userId) : 'guest';
    this.currentUserId = nextId;
    this.seenNotificationIds.clear();

    try {
      const raw = await AsyncStorage.getItem(this.getStorageKey(nextId));
      if (raw) {
        const parsed = JSON.parse(raw) as Partial<NotificationSoundPreferences>;
        this.preferences = {
          enabled: typeof parsed.enabled === 'boolean' ? parsed.enabled : DEFAULT_PREFS.enabled,
          volume:
            typeof parsed.volume === 'number' && Number.isFinite(parsed.volume)
              ? Math.min(1, Math.max(0, parsed.volume))
              : DEFAULT_PREFS.volume,
        };
      } else {
        this.preferences = { ...DEFAULT_PREFS };
      }
    } catch {
      this.preferences = { ...DEFAULT_PREFS };
    }

    if (this.audio) {
      this.audio.volume = this.preferences.volume;
    }
    this.notifyListeners();
  }

  public getPreferences(): NotificationSoundPreferences {
    return { ...this.preferences };
  }

  public getState(): {
    enabled: boolean;
    volume: number;
    isPlaying: boolean;
    isBlockedByBrowser: boolean;
  } {
    return {
      enabled: this.preferences.enabled,
      volume: this.preferences.volume,
      isPlaying: this.isPlaying,
      isBlockedByBrowser: this.isBlockedByBrowser,
    };
  }

  public async setEnabled(enabled: boolean): Promise<void> {
    this.preferences = { ...this.preferences, enabled };
    if (!enabled) {
      this.stop();
    }
    await this.persistPreferences();
    this.notifyListeners();
  }

  public async setVolume(volume: number): Promise<void> {
    const clamped = Math.min(1, Math.max(0, Number(volume.toFixed(2))));
    this.preferences = { ...this.preferences, volume: clamped };
    if (this.audio) {
      this.audio.volume = clamped;
    }
    await this.persistPreferences();
    this.notifyListeners();
  }

  private async persistPreferences(): Promise<void> {
    try {
      await AsyncStorage.setItem(
        this.getStorageKey(this.currentUserId),
        JSON.stringify(this.preferences)
      );
    } catch {
      // Ignorer les erreurs de stockage
    }
  }

  private clearStopTimer(): void {
    if (this.stopTimer) {
      clearTimeout(this.stopTimer);
      this.stopTimer = null;
    }
  }

  /**
   * Arrête proprement la lecture audio en cours.
   */
  public stop(): void {
    this.clearStopTimer();
    if (this.audio) {
      try {
        this.audio.pause();
        this.audio.currentTime = EXCERPT_START_SECONDS;
      } catch {
        // Ignorer
      }
    }
    if (this.isPlaying) {
      this.isPlaying = false;
      this.notifyListeners();
    }
  }

  /**
   * Point d'entrée unique pour toutes les notifications entrantes de l'application.
   * Empêche les doublons par notificationId et les lectures simultanées/rapprochées.
   */
  public async notifyNewNotification(notificationId?: number | string | null): Promise<boolean> {
    if (!this.preferences.enabled) {
      return false;
    }

    if (notificationId !== null && notificationId !== undefined) {
      const key = String(notificationId);
      if (this.seenNotificationIds.has(key)) {
        return false;
      }
      this.seenNotificationIds.add(key);
      // Limiter la taille du cache en mémoire
      if (this.seenNotificationIds.size > 200) {
        const first = this.seenNotificationIds.values().next().value;
        if (first !== undefined) this.seenNotificationIds.delete(first);
      }
    }

    const now = Date.now();
    if (this.isPlaying || now - this.lastPlayedAt < MIN_COOLDOWN_MS) {
      return false;
    }

    return this.playExcerpt();
  }

  /**
   * Joue un aperçu de l'extrait musical depuis les paramètres utilisateur.
   */
  public async playPreview(): Promise<boolean> {
    this.stop();
    return this.playExcerpt();
  }

  private async playExcerpt(): Promise<boolean> {
    const audio = this.ensureAudioInstance();
    if (!audio) {
      return false;
    }

    try {
      this.clearStopTimer();
      audio.pause();
      audio.muted = false;
      audio.volume = this.preferences.volume;
      audio.currentTime = EXCERPT_START_SECONDS;

      const playPromise = audio.play();
      if (playPromise && typeof playPromise.then === 'function') {
        await playPromise;
      }

      this.isPlaying = true;
      this.isUnlocked = true;
      this.isBlockedByBrowser = false;
      this.lastPlayedAt = Date.now();
      this.notifyListeners();

      this.stopTimer = setTimeout(() => {
        this.stop();
      }, EXCERPT_DURATION_MS);

      return true;
    } catch {
      this.isPlaying = false;
      this.isBlockedByBrowser = true;
      this.notifyListeners();
      return false;
    }
  }
}

export const NotificationSoundService = new NotificationSoundServiceClass();
