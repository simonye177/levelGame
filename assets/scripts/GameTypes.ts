import type { Node } from 'cc';

export const DESIGN_WIDTH = 1280;
export const DESIGN_HEIGHT = 720;
export const HALF_WIDTH = DESIGN_WIDTH * 0.5;
export const HALF_HEIGHT = DESIGN_HEIGHT * 0.5;
export const UI_LAYER = 33554432;
export const STORAGE_KEY = 'graduation-level-game-progress-v1';
export const SELECTED_LEVEL_KEY = 'graduation-level-game-selected-level-v1';

export type ScreenName = 'menu' | 'select' | 'countdown' | 'playing' | 'paused' | 'success' | 'fail';

export interface RectItem {
  x: number;
  y: number;
  width: number;
  height: number;
}

export interface MovingRectItem extends RectItem {
  rangeX: number;
  rangeY: number;
  speed: number;
  phase: number;
}

export interface StarItem {
  x: number;
  y: number;
  collected?: boolean;
}

export interface Palette {
  skyTop: [number, number, number];
  skyBottom: [number, number, number];
  hillFar: [number, number, number];
  hillNear: [number, number, number];
  platform: [number, number, number];
  movingPlatform: [number, number, number];
  accent: [number, number, number];
  star: [number, number, number];
  hazard: [number, number, number];
  goal: [number, number, number];
}

export interface LevelData {
  id: number;
  name: string;
  hint: string;
  width: number;
  recommendedTime: number;
  startX: number;
  startY: number;
  goalX: number;
  goalY: number;
  speed: number;
  palette: Palette;
  platforms: RectItem[];
  movingPlatforms: MovingRectItem[];
  hazards: RectItem[];
  movingHazards: MovingRectItem[];
  stars: StarItem[];
}

export interface ProgressData {
  unlockedLevel: number;
  bestStars: number[];
  bestTimes: number[];
  bgmEnabled: boolean;
  sfxEnabled: boolean;
}

export interface PlayerState {
  x: number;
  y: number;
  prevX: number;
  prevY: number;
  width: number;
  height: number;
  velocityY: number;
  jumpsUsed: number;
  grounded: boolean;
  ridingPlatform: number;
}

export interface FloatingCloud {
  node: Node;
  x: number;
  y: number;
  speed: number;
  width: number;
}

export interface ParticleState {
  node: Node;
  velocityX: number;
  velocityY: number;
  life: number;
  maxLife: number;
}

export interface PlatformView {
  data: RectItem;
  node: Node;
}

export interface MovingPlatformView {
  data: MovingRectItem;
  node: Node;
  currentX: number;
  currentY: number;
  deltaX: number;
  deltaY: number;
}

export interface HazardView {
  data: RectItem;
  node: Node;
}

export interface MovingHazardView {
  data: MovingRectItem;
  node: Node;
  currentX: number;
  currentY: number;
}

export interface StarView {
  data: StarItem;
  node: Node;
}

export interface GameRoots {
  backgroundRoot: Node;
  worldMaskRoot: Node;
  worldRoot: Node;
  hudRoot: Node;
  touchRoot: Node;
  overlayRoot: Node;
}
