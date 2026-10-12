import { STORAGE_KEY } from './GameTypes';
import { createDefaultProgress } from './GameData';
import type { ProgressData } from './GameTypes';

/**
 * 存档安全层：
 * - 加密：明文 JSON → XOR 异或混淆 → Base64 编码，避免直接可读/可直接修改
 * - 防篡改：对明文计算校验和一并保存；加载时重算比对，不一致则回退默认进度
 * - 隐私降级：localStorage 不可用（隐私模式/被禁用）时自动降级为内存存档，
 *   并暴露 persistent 标志供 UI 提示"进度不会保存"
 * 说明：Web 端密钥必然暴露在前端，XOR 混淆用于防普通玩家手工改档，
 * 论文中可补充讨论前端加密的边界（防君子不防小人）。
 */
const XOR_KEY = 'LvGame#2026@Cocos';
const SCHEMA_VERSION = 2;
const PROBE_KEY = '__progress_probe__';

export class ProgressStore {
  /** 存储被禁用（隐私模式等）时置 true：进度只保存在内存，不落盘 */
  static storageBlocked = false;

  private memoryProgress: ProgressData | null = null;

  load(): ProgressData {
    if (!ProgressStore.detectStorage()) {
      ProgressStore.storageBlocked = true;
    }

    let raw: string | null = null;
    try {
      raw = localStorage.getItem(STORAGE_KEY);
    } catch {
      ProgressStore.storageBlocked = true;
    }

    if (raw) {
      const decrypted = this.tryDecrypt(raw);
      if (decrypted) {
        this.memoryProgress = decrypted;
        return decrypted;
      }
      // 兼容旧版明文存档（v1）：识别成功则自动迁移为加密格式并重写
      const migrated = this.tryMigrateLegacy(raw);
      if (migrated) {
        console.log('[ProgressStore] 检测到旧版明文存档，已自动迁移为加密格式');
        this.memoryProgress = migrated;
        this.save(migrated);
        return migrated;
      }
      // 校验和失败：存档被篡改或格式损坏，回退默认进度（防作弊）
      console.warn('[ProgressStore] 存档校验失败（可能被篡改或损坏），已回退默认进度');
      return createDefaultProgress();
    }

    // 无持久存档：隐私模式下从内存读回本次会话的进度
    if (this.memoryProgress) {
      return this.memoryProgress;
    }
    return createDefaultProgress();
  }

  save(progress: ProgressData) {
    // 无论落盘是否成功，都保留一份内存副本（隐私模式降级用）
    this.memoryProgress = progress;
    try {
      localStorage.setItem(STORAGE_KEY, this.encrypt(progress));
      ProgressStore.storageBlocked = false;
    } catch {
      ProgressStore.storageBlocked = true;
      // 静默降级为内存存档，进度仅本次会话有效
    }
  }

  /** 当前进度是否会持久化保存（false 表示隐私模式/存储被禁） */
  get persistent(): boolean {
    return !ProgressStore.storageBlocked;
  }

  /** 探测 localStorage 是否真实可用（写入+删除一条探测键） */
  private static detectStorage(): boolean {
    try {
      localStorage.setItem(PROBE_KEY, '1');
      localStorage.removeItem(PROBE_KEY);
      return true;
    } catch {
      return false;
    }
  }

  /** 旧版明文存档（v1，JSON.stringify 直接存）的识别与迁移 */
  private tryMigrateLegacy(raw: string): ProgressData | null {
    try {
      const parsed = JSON.parse(raw) as ProgressData;
      if (parsed && typeof parsed === 'object' && 'unlockedLevel' in parsed && Array.isArray(parsed.bestStars)) {
        return {
          unlockedLevel: this.clamp(parsed.unlockedLevel || 1, 1, 6),
          bestStars: (parsed.bestStars || [0, 0, 0, 0, 0, 0]).slice(0, 6),
          bestTimes: (parsed.bestTimes || [0, 0, 0, 0, 0, 0]).slice(0, 6),
          bgmEnabled: parsed.bgmEnabled !== false,
          sfxEnabled: parsed.sfxEnabled !== false,
        };
      }
    } catch {
      // 不是合法 JSON，走篡改回退分支
    }
    return null;
  }

  private encrypt(progress: ProgressData): string {
    const json = JSON.stringify({ v: SCHEMA_VERSION, ...progress });
    const checksum = this.checksum(json);
    const body = this.xor(json);
    return btoa(JSON.stringify({ v: SCHEMA_VERSION, c: checksum, d: body }));
  }

  private tryDecrypt(raw: string): ProgressData | null {
    try {
      const envelope = JSON.parse(atob(raw)) as { v: number; c: string; d: string };
      if (envelope.v !== SCHEMA_VERSION) {
        return null;
      }
      const json = this.xor(envelope.d);
      if (this.checksum(json) !== envelope.c) {
        return null;
      }
      const parsed = JSON.parse(json) as ProgressData;
      return {
        unlockedLevel: this.clamp(parsed.unlockedLevel || 1, 1, 6),
        bestStars: (parsed.bestStars || [0, 0, 0, 0, 0, 0]).slice(0, 6),
        bestTimes: (parsed.bestTimes || [0, 0, 0, 0, 0, 0]).slice(0, 6),
        bgmEnabled: parsed.bgmEnabled !== false,
        sfxEnabled: parsed.sfxEnabled !== false,
      };
    } catch {
      return null;
    }
  }

  /** XOR 异或混淆（对称可逆） */
  private xor(text: string): string {
    let out = '';
    for (let i = 0; i < text.length; i++) {
      out += String.fromCharCode(text.charCodeAt(i) ^ XOR_KEY.charCodeAt(i % XOR_KEY.length));
    }
    return out;
  }

  /** djb2 校验和（32 位），用于存档完整性校验 */
  private checksum(text: string): string {
    let hash = 5381;
    for (let i = 0; i < text.length; i++) {
      hash = ((hash << 5) + hash + text.charCodeAt(i)) | 0;
    }
    return (hash >>> 0).toString(36);
  }

  private clamp(value: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, value));
  }
}
