import { Color, Graphics, Node, NodePool, UIOpacity, UITransform, Vec3 } from 'cc';
import {
  HALF_HEIGHT,
  HALF_WIDTH,
  type HazardView,
  type LevelData,
  type MovingHazardView,
  type MovingPlatformView,
  type ParticleState,
  type PlatformView,
  type PlayerState,
  type StarView,
} from './GameTypes';
import { GameNodeFactory } from './GameNodeFactory';

/**
 * 世界渲染器：平台、移动平台、倒刺、星星、终点、角色全部由预制体实例化。
 * 不再创建 Graphics 兜底、不再运行时加载贴图；碰撞尺寸与节点尺寸严格一致。
 */
export class WorldRenderer {
  private readonly particlePool = new NodePool();
  private particles: ParticleState[] = [];

  private platformViews: PlatformView[] = [];
  private movingPlatformViews: MovingPlatformView[] = [];
  private hazardViews: HazardView[] = [];
  private movingHazardViews: MovingHazardView[] = [];
  private starViews: StarView[] = [];
  private playerNode: Node | null = null;
  private goalNode: Node | null = null;

  constructor(
    private readonly worldRoot: Node,
    private readonly factory: GameNodeFactory,
  ) {}

  build(level: LevelData) {
    this.factory.clearChildren(this.worldRoot);
    this.platformViews = [];
    this.movingPlatformViews = [];
    this.hazardViews = [];
    this.movingHazardViews = [];
    this.starViews = [];

    level.platforms.forEach((data) => {
      const node = this.factory.spawn('platform', this.worldRoot, 'Platform', Vec3.ZERO, data.width, data.height);
      this.platformViews.push({ data, node });
    });

    level.movingPlatforms.forEach((data) => {
      const node = this.factory.spawn('platform', this.worldRoot, 'Platform', Vec3.ZERO, data.width, data.height);
      this.movingPlatformViews.push({ data, node, currentX: data.x, currentY: data.y, deltaX: 0, deltaY: 0 });
    });

    level.hazards.forEach((data) => {
      const node = this.factory.spawn('hazard', this.worldRoot, 'Hazard', Vec3.ZERO, data.width, data.height);
      this.hazardViews.push({ data, node });
    });

    level.movingHazards.forEach((data) => {
      const node = this.factory.spawn('hazard', this.worldRoot, 'Hazard', Vec3.ZERO, data.width, data.height);
      this.movingHazardViews.push({ data, node, currentX: data.x, currentY: data.y });
    });

    level.stars.forEach((data) => {
      data.collected = false;
      const node = this.factory.spawn('star', this.worldRoot, 'Star', Vec3.ZERO, 40, 40);
      this.starViews.push({ data, node });
    });

    this.goalNode = this.factory.spawn('goal', this.worldRoot, 'Goal', Vec3.ZERO, 72, 140);

    this.playerNode = this.factory.spawn('player', this.worldRoot, 'Player', Vec3.ZERO, 54, 64);
  }

  updateMovingObjects(time: number) {
    this.movingPlatformViews.forEach((platform) => {
      const previousX = platform.currentX;
      const previousY = platform.currentY;
      platform.currentX = platform.data.x + Math.sin(time * platform.data.speed + platform.data.phase) * platform.data.rangeX;
      platform.currentY = platform.data.y + Math.cos(time * platform.data.speed + platform.data.phase) * platform.data.rangeY;
      platform.deltaX = platform.currentX - previousX;
      platform.deltaY = platform.currentY - previousY;
    });

    this.movingHazardViews.forEach((hazard) => {
      hazard.currentX = hazard.data.x + Math.sin(time * hazard.data.speed + hazard.data.phase) * hazard.data.rangeX;
      hazard.currentY = hazard.data.y + Math.cos(time * hazard.data.speed + hazard.data.phase) * hazard.data.rangeY;
    });
  }

  render(level: LevelData, player: PlayerState, cameraX: number, levelTimer: number, screenTime: number, viewHalfWidth = HALF_WIDTH) {
    this.platformViews.forEach((platform) => {
      this.positionWorldNode(platform.node, platform.data.x, platform.data.y, cameraX, viewHalfWidth);
    });

    this.movingPlatformViews.forEach((platform) => {
      this.positionWorldNode(platform.node, platform.currentX, platform.currentY, cameraX, viewHalfWidth);
      const scale = 1 + Math.sin(screenTime * 2 + platform.data.phase) * 0.02;
      platform.node.setScale(new Vec3(scale, 1, 1));
    });

    this.hazardViews.forEach((hazard) => {
      this.positionWorldNode(hazard.node, hazard.data.x, hazard.data.y, cameraX, viewHalfWidth);
    });

    this.movingHazardViews.forEach((hazard) => {
      this.positionWorldNode(hazard.node, hazard.currentX, hazard.currentY, cameraX, viewHalfWidth);
    });

    this.starViews.forEach((star, index) => {
      if (star.data.collected) {
        return;
      }
      const bob = Math.sin(levelTimer * 4 + index) * 7;
      const scale = 1 + Math.sin(levelTimer * 5 + index) * 0.1;
      this.positionWorldNode(star.node, star.data.x, star.data.y + bob, cameraX, viewHalfWidth);
      star.node.setScale(new Vec3(scale, scale, 1));
      star.node.active = true;
    });

    if (this.goalNode) {
      const flagOffset = Math.sin(levelTimer * 2.8) * 8;
      this.positionWorldNode(this.goalNode, level.goalX, level.goalY + flagOffset, cameraX, viewHalfWidth);
    }

    if (this.playerNode) {
      this.positionWorldNode(this.playerNode, player.x, player.y, cameraX, viewHalfWidth);
    }
  }

  updateParticles(dt: number, cameraX: number) {
    for (let i = this.particles.length - 1; i >= 0; i--) {
      const particle = this.particles[i];
      particle.life -= dt;
      if (particle.life <= 0) {
        this.particles.splice(i, 1);
        particle.node.removeFromParent();
        particle.node.active = false;
        this.particlePool.put(particle.node);
        continue;
      }

      particle.velocityY -= 620 * dt;
      const pos = particle.node.position;
      particle.node.setPosition(pos.x + particle.velocityX * dt, pos.y + particle.velocityY * dt, 0);
      const opacity = particle.node.getComponent(UIOpacity);
      if (opacity) {
        opacity.opacity = Math.floor((particle.life / particle.maxLife) * 255);
      }
    }

    if (cameraX !== 0) {
      this.particles.forEach((particle) => {
        const pos = particle.node.position;
        particle.node.setPosition(pos.x, pos.y, 0);
      });
    }
  }

  spawnBurst(worldX: number, worldY: number, color: Color, count: number, cameraX: number, viewHalfWidth = HALF_WIDTH) {
    for (let i = 0; i < count; i++) {
      const node = this.particlePool.size() > 0 ? this.particlePool.get()! : this.createParticleNode(color);
      const graphics = node.getComponent(Graphics)!;
      graphics.clear();
      graphics.fillColor = color;
      graphics.circle(0, 0, 4 + (i % 3));
      graphics.fill();
      node.active = true;
      this.worldRoot.addChild(node);
      this.positionWorldNode(node, worldX, worldY, cameraX, viewHalfWidth);
      this.particles.push({
        node,
        velocityX: -120 + Math.random() * 240,
        velocityY: 110 + Math.random() * 230,
        life: 0.45 + Math.random() * 0.3,
        maxLife: 0.75,
      });
    }
  }

  getPlayerNode(): Node | null {
    return this.playerNode;
  }

  getPlatformViews(): PlatformView[] {
    return this.platformViews;
  }

  getMovingPlatformViews(): MovingPlatformView[] {
    return this.movingPlatformViews;
  }

  getHazardViews(): HazardView[] {
    return this.hazardViews;
  }

  getMovingHazardViews(): MovingHazardView[] {
    return this.movingHazardViews;
  }

  getStarViews(): StarView[] {
    return this.starViews;
  }

  /** 跳跃/收集时的装饰粒子没有美术资源，保留程序化绘制（不属于美术兜底） */
  private createParticleNode(color: Color): Node {
    const node = new Node('Particle');
    node.layer = this.worldRoot.layer;
    const transform = node.addComponent(UITransform);
    transform.setContentSize(16, 16);
    const graphics = node.addComponent(Graphics);
    graphics.fillColor = color;
    graphics.circle(0, 0, 4);
    graphics.fill();
    node.addComponent(UIOpacity);
    return node;
  }

  private positionWorldNode(node: Node, worldX: number, worldY: number, cameraX: number, viewHalfWidth = HALF_WIDTH) {
    node.setPosition(worldX - cameraX - viewHalfWidth, worldY - HALF_HEIGHT, 0);
  }
}

