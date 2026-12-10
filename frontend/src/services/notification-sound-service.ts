import { Platform } from 'react-native';

const PUBLIC_AUDIO_PATH = '/sounds/08-valise.mp3';
// eslint-disable-next-line @typescript-eslint/no-require-imports
const BUNDLED_AUDIO_ASSET = require('@/assets/sounds/08-valise.mp3');

const DEFAULT_VOLUME = 0.85;

class NotificationSoundServiceClass {
  private audio: HTMLAudioElement | null = null;
  private isPlaying = false;
  private isUnlocked = false;
  private pendingPlayAfterUnlock = false;
  private hasUnread = false;
  private interactionListenersBound = false;

  constructor() {
    this.bindUserInteractionUnlock();
  }

  private resolveAudioSource(): string {
    if (typeof BUNDLED_AUDIO_ASSET === 'string' && BUNDLED_AUDIO_ASSET.length > 0) {
      return BUNDLED_AUDIO_ASSET;
    }
    if (
      BUNDLED_AUDIO_ASSET &&
      typeof BUNDLED_AUDIO_ASSET === 'object' &&
      'uri' in BUNDLED_AUDIO_ASSET &&
      typeof (BUNDLED_AUDIO_ASSET as { uri?: unknown }).uri === 'string'
    ) {
      return (BUNDLED_AUDIO_ASSET as { uri: string }).uri;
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
      audio.loop = true;
      audio.volume = DEFAULT_VOLUME;
      audio.addEventListener('error', () => {
        this.isPlaying = false;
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
      if (this.isUnlocked && !this.pendingPlayAfterUnlock) return;
      void this.unlockAudio();
    };

    window.addEventListener('pointerdown', handleFirstInteraction, { passive: true });
    window.addEventListener('click', handleFirstInteraction, { passive: true });
    window.addEventListener('keydown', handleFirstInteraction, { passive: true });
    window.addEventListener('touchstart', handleFirstInteraction, { passive: true });
  }

  /**
   * Débloque la lecture audio auprès du navigateur lors de la première interaction utilisateur
   * et lance la boucle si des notifications non lues sont en attente.
   */
  public async unlockAudio(): Promise<boolean> {
    const audio = this.ensureAudioInstance();
    if (!audio) return false;

    if (this.isUnlocked) {
      if (this.pendingPlayAfterUnlock && this.hasUnread) {
        this.pendingPlayAfterUnlock = false;
        return this.startLoop();
      }
      return true;
    }

    try {
      const prevMuted = audio.muted;
      audio.muted = true;
      const playPromise = audio.play();
      if (playPromise && typeof playPromise.then === 'function') {
        await playPromise;
      }
      audio.pause();
      audio.currentTime = 0;
      audio.muted = prevMuted;
      this.isUnlocked = true;

      if ((this.pendingPlayAfterUnlock || this.hasUnread) && this.hasUnread) {
        this.pendingPlayAfterUnlock = false;
        return this.startLoop();
      }

      return true;
    } catch {
      return false;
    }
  }

  /**
   * Synchronise l'état de la sonnerie avec le nombre réel de notifications non lues en base.
   * - Si unreadCount > 0 : démarre ou maintient la boucle sans interruption.
   * - Si unreadCount <= 0 : arrête immédiatement la sonnerie.
   */
  public syncUnreadCount(unreadCount: number): void {
    const shouldRing = unreadCount > 0;
    this.hasUnread = shouldRing;

    if (shouldRing) {
      if (!this.isPlaying) {
        void this.startLoop();
      }
    } else {
      this.pendingPlayAfterUnlock = false;
      this.stop();
    }
  }

  /**
   * Point d'entrée appelé lors de la détection d'une nouvelle notification entrante.
   * Démarre la boucle si elle n'est pas déjà active.
   */
  public async notifyNewNotification(_notificationId?: number | string | null): Promise<boolean> {
    this.hasUnread = true;
    if (this.isPlaying) {
      return true;
    }
    return this.startLoop();
  }

  /**
   * Réinitialise l'état sonore lors d'un changement ou d'une déconnexion utilisateur.
   */
  public resetSession(): void {
    this.hasUnread = false;
    this.pendingPlayAfterUnlock = false;
    this.stop();
  }

  /**
   * Arrête proprement la lecture audio en cours.
   */
  public stop(): void {
    if (this.audio) {
      try {
        this.audio.pause();
        this.audio.currentTime = 0;
      } catch {
        // Ignorer
      }
    }
    this.isPlaying = false;
  }

  private async startLoop(): Promise<boolean> {
    if (!this.hasUnread) {
      return false;
    }

    const audio = this.ensureAudioInstance();
    if (!audio) {
      return false;
    }

    if (this.isPlaying && !audio.paused) {
      return true;
    }

    try {
      audio.loop = true;
      audio.muted = false;
      audio.volume = DEFAULT_VOLUME;

      const playPromise = audio.play();
      if (playPromise && typeof playPromise.then === 'function') {
        await playPromise;
      }

      this.isPlaying = true;
      this.isUnlocked = true;
      this.pendingPlayAfterUnlock = false;
      return true;
    } catch {
      this.isPlaying = false;
      this.pendingPlayAfterUnlock = true;
      return false;
    }
  }
}

export const NotificationSoundService = new NotificationSoundServiceClass();
