import { STORAGE_KEY } from './GameTypes';
import { createDefaultProgress } from './GameData';
import type { ProgressData } from './GameTypes';

export class ProgressStore {
  load(): ProgressData {
    try {
      const raw = localStorage.getItem(STORAGE_KEY);
      if (!raw) {
        return createDefaultProgress();
      }

      const parsed = JSON.parse(raw) as ProgressData;
      return {
        unlockedLevel: this.clamp(parsed.unlockedLevel || 1, 1, 6),
        bestStars: (parsed.bestStars || [0, 0, 0, 0, 0, 0]).slice(0, 6),
        bestTimes: (parsed.bestTimes || [0, 0, 0, 0, 0, 0]).slice(0, 6),
        bgmEnabled: parsed.bgmEnabled !== false,
        sfxEnabled: parsed.sfxEnabled !== false,
      };
    } catch {
      return createDefaultProgress();
    }
  }

  save(progress: ProgressData) {
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(progress));
    } catch {
      // Ignore storage errors in restricted preview environments.
    }
  }

  private clamp(value: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, value));
  }
}
