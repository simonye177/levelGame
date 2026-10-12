import { Node } from 'cc';
import type { LevelData, MovingPlatformView, PlayerState, PlatformView, RectItem } from './GameTypes';

const PLATFORM_FRAME_HEIGHT = 192;
const PLATFORM_TOP_TRANSPARENT_PIXELS = 59;
const PLAYER_FOOT_INSET = 1;

/**
 * 玩家控制器（模块拆分）：负责角色运动物理与平台碰撞判定。
 * - 自动向右移动、重力、跳跃/二段跳
 * - 静态平台与移动平台的地面碰撞
 * - 角色挤压/拉伸的落地反馈
 * 玩法判定（收集、陷阱、掉落、过关）由上层 GameSceneController 依据 state 与 getRect() 完成。
 */
export class PlayerController {
  state: PlayerState;

  constructor(state: PlayerState) {
    this.state = state;
  }

  /** 每帧运动与平台碰撞（原 GameSceneController.updatePlayer） */
  update(dt: number, level: LevelData, staticPlatforms: PlatformView[], movingPlatforms: MovingPlatformView[], playerNode: Node | null) {
    const player = this.state;
    player.prevX = player.x;
    player.prevY = player.y;

    // 骑乘移动平台：跟随平台位移
    if (player.grounded && player.ridingPlatform >= 0) {
      const ride = movingPlatforms[player.ridingPlatform];
      if (ride) {
        player.x += ride.deltaX;
        player.y += ride.deltaY;
      }
    }

    player.grounded = false;
    player.ridingPlatform = -1;
    player.x += level.speed * dt;
    player.velocityY -= 1800 * dt;
    player.y += player.velocityY * dt;

    const platformList: RectItem[] = [
      ...staticPlatforms.map((platform) => platform.data),
      ...movingPlatforms.map((platform) => ({
        x: platform.currentX,
        y: platform.currentY,
        width: platform.data.width,
        height: platform.data.height,
      })),
    ];

    const previousBottom = player.prevY - player.height * 0.5 + PLAYER_FOOT_INSET;
    const currentBottom = player.y - player.height * 0.5 + PLAYER_FOOT_INSET;
    const left = player.x - player.width * 0.5 + 10;
    const right = player.x + player.width * 0.5 - 10;

    for (let i = 0; i < platformList.length; i++) {
      const platform = platformList[i];
      const platformLeft = platform.x - platform.width * 0.5;
      const platformRight = platform.x + platform.width * 0.5;
      // The platform sprite has transparent pixels above its visible surface.
      const platformTop = platform.y + platform.height * 0.5
        - platform.height * PLATFORM_TOP_TRANSPARENT_PIXELS / PLATFORM_FRAME_HEIGHT;
      if (right > platformLeft && left < platformRight && player.velocityY <= 0 && previousBottom >= platformTop - 2 && currentBottom <= platformTop + 4) {
        player.y = platformTop + player.height * 0.5 - PLAYER_FOOT_INSET;
        player.velocityY = 0;
        player.grounded = true;
        player.jumpsUsed = 0;
        if (i >= staticPlatforms.length) {
          player.ridingPlatform = i - staticPlatforms.length;
        }
        break;
      }
    }

    // 落地挤压 / 空中拉伸的缩放反馈
    if (playerNode) {
      const squash = player.grounded ? 1 + Math.min(0.08, Math.abs(player.velocityY) * 0.00003) : 0.94;
      playerNode.setScale(1.04, squash, 1);
    }
  }

  /** 尝试起跳（单跳/二段跳）；返回是否成功起跳 */
  tryJump(): boolean {
    const player = this.state;
    if (player.jumpsUsed >= 2) {
      return false;
    }
    player.jumpsUsed += 1;
    player.grounded = false;
    player.velocityY = player.jumpsUsed === 1 ? 760 : 700;
    return true;
  }

  /** 玩家碰撞盒（比视觉略小，判定更宽容） */
  getRect(): RectItem {
    const player = this.state;
    return {
      x: player.x,
      y: player.y,
      width: player.width - 12,
      height: player.height - 8,
    };
  }

  static rectsOverlap(a: RectItem, b: RectItem): boolean {
    return Math.abs(a.x - b.x) * 2 < a.width + b.width && Math.abs(a.y - b.y) * 2 < a.height + b.height;
  }
}
