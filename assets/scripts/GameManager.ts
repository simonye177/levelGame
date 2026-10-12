import type { LevelData } from './GameTypes';

/**
 * 游戏状态管理器（模块拆分）：集中管理对局状态机与计时。
 * 状态流转：countdown → playing → paused / success / fail
 * - 倒计时自动进入对局
 * - 暂停 / 恢复 / 结算的合法性判定
 * - 星级计算规则
 * UI 表现、存档、音效由上层 GameSceneController 依据 manager 状态驱动。
 */
export class GameManager {
  screen: 'countdown' | 'playing' | 'paused' | 'success' | 'fail' = 'countdown';
  screenTime = 0;
  levelTimer = 0;
  countdown = 3;
  levelFinished = false;

  /** 每帧推进计时；倒计时结束自动进入 playing（返回是否刚完成倒计时） */
  update(dt: number): boolean {
    this.screenTime += dt;
    if (this.screen === 'countdown') {
      this.countdown -= dt;
      if (this.countdown <= -0.3) {
        this.screen = 'playing';
        this.screenTime = 0;
        return true;
      }
    } else if (this.screen === 'playing') {
      this.levelTimer += dt;
    }
    return false;
  }

  /** 暂停：仅对局中可暂停，返回是否成功 */
  pause(): boolean {
    if (this.screen !== 'playing') {
      return false;
    }
    this.screen = 'paused';
    return true;
  }

  /** 恢复：仅暂停中可恢复，返回是否成功 */
  resume(): boolean {
    if (this.screen !== 'paused') {
      return false;
    }
    this.screen = 'playing';
    return true;
  }

  /** 结算标记：返回是否首次结算（防重复触发） */
  finish(success: boolean): boolean {
    if (this.levelFinished) {
      return false;
    }
    this.levelFinished = true;
    this.screen = success ? 'success' : 'fail';
    return true;
  }

  /** 开局重置 */
  reset() {
    this.screen = 'countdown';
    this.screenTime = 0;
    this.levelTimer = 0;
    this.countdown = 3;
    this.levelFinished = false;
  }

  /** 星级：1 星保底；星星达标 +1；集齐或达到推荐时间 +1（上限 3 星） */
  calculateRank(level: LevelData, stars: number, time: number): number {
    let rank = 1;
    if (stars >= Math.ceil(level.stars.length * 0.6)) {
      rank += 1;
    }
    if (stars === level.stars.length || time <= level.recommendedTime) {
      rank += 1;
    }
    return Math.min(3, rank);
  }
}
