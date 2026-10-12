import { JsonAsset, resources } from 'cc';
import type { LevelData, PlayerState, ProgressData } from './GameTypes';

export function createDefaultProgress(): ProgressData {
  return {
    unlockedLevel: 1,
    bestStars: [0, 0, 0, 0, 0, 0],
    bestTimes: [0, 0, 0, 0, 0, 0],
    bgmEnabled: true,
    sfxEnabled: true,
  };
}

export function createPlayerState(): PlayerState {
  return {
    x: 80,
    y: 180,
    prevX: 80,
    prevY: 180,
    width: 44,
    height: 64,
    velocityY: 0,
    jumpsUsed: 0,
    grounded: false,
    ridingPlatform: -1,
  };
}

/**
 * 关卡配置外置（论文"配置驱动"设计）：
 * 6 关的全部参数（出生点、平台、地刺、移动平台、星星、配色、速度、时间上限）
 * 存放在 assets/resources/levels.json，改关卡布局不需要修改任何代码。
 * 加载时做结构校验，配置损坏时抛出明确错误，避免脏数据进入运行时。
 */
export function loadLevels(): Promise<LevelData[]> {
  return new Promise((resolve, reject) => {
    resources.load('levels', JsonAsset, (error, asset) => {
      if (error || !asset) {
        reject(new Error(`关卡配置加载失败: ${error?.message ?? '未知错误'}`));
        return;
      }
      try {
        const data = asset.json as { version?: number; levels?: unknown };
        const levels = validateLevels(data);
        resolve(levels);
      } catch (e) {
        reject(e);
      }
    });
  });
}

/**
 * 生成压测关卡（论文性能实验专用，不写入 levels.json）：
 * URL 携带 stress=1 时替换正常关卡，用于采集优化前后性能数据。
 * 平台连续排布避免角色中途坠落，保证采样窗口完整；
 * 地刺与移动地刺置于平台表面下方，角色沿平台顶奔跑不会误触。
 */
export function buildStressLevel(): LevelData {
  const platforms = [];
  const movingPlatforms = [];
  const hazards = [];
  const movingHazards = [];
  const stars = [];
  // 极限密度：约 1570 平台 + 1570 星星 + 590 地刺 + 60 移动平台 + 60 移动地刺 ≈ 3850 节点
  for (let x = 80; x < 15800; x += 10) {
    platforms.push({ x, y: 140, width: 32, height: 40 });
    stars.push({ x: x + 6, y: 215 });
    if (x % 240 < 90 && x >= 530) {
      // 地刺放在平台表面下方更深处，出生区（x<530）不放，避免角色出生下落时误触
      hazards.push({ x: x + 15, y: 70, width: 90, height: 28 });
    }
  }
  for (let i = 0; i < 60; i++) {
    // 移动平台置于角色可达高度之上（不干扰奔跑路径），仅保留每帧更新负载
    movingPlatforms.push({
      x: 300 + i * 260, y: 340 + Math.sin(i * 0.7) * 30, width: 110, height: 36,
      speed: 0.9 + (i % 3) * 0.35, phase: i * 0.8, rangeX: 60, rangeY: 25,
    });
  }
  for (let i = 0; i < 60; i++) {
    movingHazards.push({
      x: 900 + i * 260, y: 5 + Math.cos(i * 0.6) * 15, width: 80, height: 26,
      speed: 1.0 + (i % 3) * 0.3, phase: i * 0.5, rangeX: 55, rangeY: 20,
    });
  }
  return {
    id: 99,
    name: '性能压测关',
    hint: '压测模式：海量平台/星星/地刺，用于采集优化前后性能数据。',
    width: 16200,
    recommendedTime: 90,
    startX: 80,
    startY: 185,
    goalX: 15600,
    goalY: 210,
    speed: 300,
    palette: {
      skyTop: [64, 111, 201], skyBottom: [118, 170, 255],
      hillFar: [72, 111, 175], hillNear: [57, 83, 138],
      platform: [84, 117, 181], movingPlatform: [93, 177, 160],
      accent: [255, 189, 86], star: [255, 217, 101],
      hazard: [239, 91, 91], goal: [255, 141, 87],
    },
    platforms, movingPlatforms, hazards, movingHazards, stars,
  };
}

/** 关卡配置结构校验：逐关检查必要字段与数组类型，任一异常即拒绝整份配置 */
function validateLevels(data: { version?: number; levels?: unknown }): LevelData[] {
  if (!data || !Array.isArray(data.levels) || data.levels.length === 0) {
    throw new Error('关卡配置格式错误：缺少 levels 数组');
  }

  const levels = data.levels as Partial<LevelData>[];
  return levels.map((level, index) => {
    const id = index + 1;
    if (typeof level !== 'object' || level === null) {
      throw new Error(`第 ${id} 关配置不是对象`);
    }
    const requiredStrings: Array<keyof LevelData> = ['name', 'hint'];
    for (const key of requiredStrings) {
      if (typeof level[key] !== 'string' || (level[key] as string).length === 0) {
        throw new Error(`第 ${id} 关缺少字段: ${String(key)}`);
      }
    }
    const requiredNumbers: Array<keyof LevelData> = ['width', 'recommendedTime', 'startX', 'startY', 'goalX', 'goalY', 'speed'];
    for (const key of requiredNumbers) {
      if (typeof level[key] !== 'number' || !Number.isFinite(level[key] as number)) {
        throw new Error(`第 ${id} 关缺少数值字段: ${String(key)}`);
      }
    }
    if (!level.palette || typeof level.palette !== 'object') {
      throw new Error(`第 ${id} 关缺少配色字段: palette`);
    }
    const arrays: Array<keyof LevelData> = ['platforms', 'movingPlatforms', 'hazards', 'movingHazards', 'stars'];
    for (const key of arrays) {
      if (!Array.isArray(level[key])) {
        throw new Error(`第 ${id} 关缺少数组字段: ${String(key)}`);
      }
    }
    return level as LevelData;
  });
}
