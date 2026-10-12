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
import { GameNodeFactory, type PrefabKey } from './GameNodeFactory';

/** 可视剔除的额外边距（px）：对象刚移出屏幕边缘时仍保留一小段更新，避免瞬间消失 */
const CULL_MARGIN = 120;

/** 二分下界：返回第一个 x >= target 的索引（数组须按 x 升序） */
function lowerBound(arr: number[], target: number): number {
  let lo = 0;
  let hi = arr.length;
  while (lo < hi) {
    const mid = (lo + hi) >> 1;
    if (arr[mid] < target) {
      lo = mid + 1;
    } else {
      hi = mid;
    }
  }
  return lo;
}

/** 二分上界：返回第一个 x > target 的索引（数组须按 x 升序） */
function upperBound(arr: number[], target: number): number {
  let lo = 0;
  let hi = arr.length;
  while (lo < hi) {
    const mid = (lo + hi) >> 1;
    if (arr[mid] <= target) {
      lo = mid + 1;
    } else {
      hi = mid;
    }
  }
  return lo;
}

/** 渲染模式：optimized=对象池+可视剔除+复用Vec3（论文优化后）；baseline=优化前行为（每次全新建、每帧全更新、每帧 new Vec3） */
export type RenderMode = 'optimized' | 'baseline';

/**
 * 世界渲染器：平台、移动平台、倒刺、星星、终点、角色全部由预制体实例化。
 * 性能优化（论文实验点）：
 * - 对象池：星星 / 平台 / 地刺跨关卡复用（NodePool），切关不再逐个 destroy，减少 GC；
 *   粒子沿用对象池。终点/角色每关仅 1 个，直接销毁（池化收益为零）。
 * - 可视剔除：每帧只更新相机可视范围内的对象，屏幕外对象跳过 setPosition/缩放，
 *   减少每帧无效的节点状态写入。
 * - 复用临时对象：缩放使用类级复用 Vec3，避免每帧 new Vec3 造成堆分配与 GC 压力。
 * 压测开关（论文性能对比实验）：构造时传入 mode='baseline' 会关闭上述三项优化，
 * 恢复优化前的行为（全新建/全更新/每帧 new），用于采集优化前后对比数据。
 */
export class WorldRenderer {
  private readonly particlePool = new NodePool();
  private readonly platformPool = new NodePool();
  private readonly hazardPool = new NodePool();
  private readonly starPool = new NodePool();

  /** 复用临时 Vec3，消除每帧堆分配 */
  private readonly tempScale = new Vec3();

  private particles: ParticleState[] = [];

  private platformViews: PlatformView[] = [];
  private movingPlatformViews: MovingPlatformView[] = [];
  private hazardViews: HazardView[] = [];
  private movingHazardViews: MovingHazardView[] = [];
  private starViews: StarView[] = [];
  private playerNode: Node | null = null;
  private goalNode: Node | null = null;

  /** 二分可视区间渲染：按 x 升序的坐标索引 + 上一帧激活区间，实现 O(log n + k) 遍历（论文实验点：减少对象遍历） */
  private platformXs: number[] = [];
  private hazardXs: number[] = [];
  private starXs: number[] = [];
  private platformHalfWidth = 0;
  private hazardHalfWidth = 0;
  private platformRange = { start: 0, end: 0 };
  private hazardRange = { start: 0, end: 0 };
  private starRange = { start: 0, end: 0 };

  /** 压测统计：render() 每帧 JS 耗时累计（论文数据点：优化前后每帧更新开销对比） */
  private renderMsTotal = 0;
  private renderFrameCount = 0;

  constructor(
    private readonly worldRoot: Node,
    private readonly factory: GameNodeFactory,
    private readonly mode: RenderMode = 'optimized',
  ) {}

  build(level: LevelData) {
    // 上一关的实体节点回收进对象池（不再逐个 destroy）
    this.recycleAll();

    level.platforms.forEach((data) => {
      const node = this.takeNode('platform', this.platformPool, 'Platform', data.width, data.height);
      this.platformViews.push({ data, node });
    });

    level.movingPlatforms.forEach((data) => {
      const node = this.takeNode('platform', this.platformPool, 'Platform', data.width, data.height);
      this.movingPlatformViews.push({ data, node, currentX: data.x, currentY: data.y, deltaX: 0, deltaY: 0 });
    });

    level.hazards.forEach((data) => {
      const node = this.takeNode('hazard', this.hazardPool, 'Hazard', data.width, data.height);
      this.hazardViews.push({ data, node });
    });

    level.movingHazards.forEach((data) => {
      const node = this.takeNode('hazard', this.hazardPool, 'Hazard', data.width, data.height);
      this.movingHazardViews.push({ data, node, currentX: data.x, currentY: data.y });
    });

    level.stars.forEach((data) => {
      data.collected = false;
      const node = this.takeNode('star', this.starPool, 'Star', 40, 40);
      this.starViews.push({ data, node });
    });

    // 终点/角色每关各 1 个：池化收益为零，直接实例化（旧的在 recycleAll 里已回收）
    this.goalNode = this.factory.spawn('goal', this.worldRoot, 'Goal', Vec3.ZERO, 72, 140);
    this.playerNode = this.factory.spawn('player', this.worldRoot, 'Player', Vec3.ZERO, 54, 64);
    this.goalNode.active = false;
    this.playerNode.active = false;

    // 静态对象按 x 升序 + 坐标索引：为二分可视区间渲染做准备（构建期一次性 O(n log n)）
    this.platformViews.sort((a, b) => a.data.x - b.data.x);
    this.hazardViews.sort((a, b) => a.data.x - b.data.x);
    this.starViews.sort((a, b) => a.data.x - b.data.x);
    this.platformXs = this.platformViews.map((v) => v.data.x);
    this.hazardXs = this.hazardViews.map((v) => v.data.x);
    this.starXs = this.starViews.map((v) => v.data.x);
    this.platformHalfWidth = this.platformViews.reduce((max, v) => Math.max(max, v.data.width * 0.5), 0);
    this.hazardHalfWidth = this.hazardViews.reduce((max, v) => Math.max(max, v.data.width * 0.5), 0);
    this.platformRange.start = 0;
    this.platformRange.end = 0;
    this.hazardRange.start = 0;
    this.hazardRange.end = 0;
    this.starRange.start = 0;
    this.starRange.end = 0;
  }

  /** 把本关全部实体节点按类型回收进对象池，清空视图数组 */
  private recycleAll() {
    if (this.mode === 'baseline') {
      // 优化前行为：切关全部 destroy（对象池收益为零，制造每关全新建压力）
      this.platformViews.forEach((view) => this.destroyNode(view.node));
      this.movingPlatformViews.forEach((view) => this.destroyNode(view.node));
      this.hazardViews.forEach((view) => this.destroyNode(view.node));
      this.movingHazardViews.forEach((view) => this.destroyNode(view.node));
      this.starViews.forEach((view) => this.destroyNode(view.node));
    } else {
      this.platformViews.forEach((view) => this.putPool(this.platformPool, view.node));
      this.movingPlatformViews.forEach((view) => this.putPool(this.platformPool, view.node));
      this.hazardViews.forEach((view) => this.putPool(this.hazardPool, view.node));
      this.movingHazardViews.forEach((view) => this.putPool(this.hazardPool, view.node));
      this.starViews.forEach((view) => this.putPool(this.starPool, view.node));
    }
    if (this.goalNode) {
      this.goalNode.removeFromParent();
      this.goalNode.destroy();
    }
    if (this.playerNode) {
      this.playerNode.removeFromParent();
      this.playerNode.destroy();
    }
    this.platformViews = [];
    this.movingPlatformViews = [];
    this.hazardViews = [];
    this.movingHazardViews = [];
    this.starViews = [];
    this.goalNode = null;
    this.playerNode = null;
  }

  /** 从池取节点复用；池空则实例化新预制体（baseline 模式恒走全新建路径） */
  private takeNode(key: PrefabKey, pool: NodePool, name: string, width: number, height: number): Node {
    if (this.mode === 'optimized' && pool.size() > 0) {
      const node = pool.get()!;
      node.name = name;
      node.active = false;
      node.setPosition(0, 0, 0);
      const transform = node.getComponent(UITransform);
      if (transform) {
        transform.setContentSize(width, height);
      }
      this.worldRoot.addChild(node);
      return node;
    }
    const node = this.factory.spawn(key, this.worldRoot, name, Vec3.ZERO, width, height);
    node.active = false;
    return node;
  }

  private putPool(pool: NodePool, node: Node) {
    node.removeFromParent();
    node.active = false;
    pool.put(node);
  }

  private destroyNode(node: Node) {
    node.removeFromParent();
    node.destroy();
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
    const rStart = performance.now();
    if (this.mode === 'baseline') {
      // 优化前行为：屏幕外对象也全量更新、每帧 new Vec3（与优化后的渲染工作量形成对比）
      this.platformViews.forEach((platform) => {
        this.positionWorldNode(platform.node, platform.data.x, platform.data.y, cameraX, viewHalfWidth);
        platform.node.active = true;
      });

      this.movingPlatformViews.forEach((platform) => {
        this.positionWorldNode(platform.node, platform.currentX, platform.currentY, cameraX, viewHalfWidth);
        platform.node.setScale(new Vec3(1 + Math.sin(screenTime * 2 + platform.data.phase) * 0.02, 1, 1));
        platform.node.active = true;
      });

      this.hazardViews.forEach((hazard) => {
        this.positionWorldNode(hazard.node, hazard.data.x, hazard.data.y, cameraX, viewHalfWidth);
        hazard.node.active = true;
      });

      this.movingHazardViews.forEach((hazard) => {
        this.positionWorldNode(hazard.node, hazard.currentX, hazard.currentY, cameraX, viewHalfWidth);
        hazard.node.active = true;
      });

      this.starViews.forEach((star, index) => {
        if (star.data.collected) {
          star.node.active = false;
          return;
        }
        const bob = Math.sin(levelTimer * 4 + index) * 7;
        const scale = 1 + Math.sin(levelTimer * 5 + index) * 0.1;
        this.positionWorldNode(star.node, star.data.x, star.data.y + bob, cameraX, viewHalfWidth);
        star.node.setScale(new Vec3(scale, scale, 1));
        star.node.active = true;
      });
    } else {
      // cameraX 是视口左边界；按完整视口和物体宽度筛选，避免右半屏平台被提前剔除。
      const camLeft = cameraX - CULL_MARGIN;
      const camRight = cameraX + viewHalfWidth * 2 + CULL_MARGIN;

      this.renderSorted(
        this.platformViews,
        this.platformXs,
        camLeft - this.platformHalfWidth,
        camRight + this.platformHalfWidth,
        (platform) => {
          this.positionWorldNode(platform.node, platform.data.x, platform.data.y, cameraX, viewHalfWidth);
          platform.node.active = true;
        },
        this.platformRange,
      );

      // 移动平台数量少，直接全量更新（复用临时 Vec3 避免每帧堆分配）
      this.movingPlatformViews.forEach((platform) => {
        this.positionWorldNode(platform.node, platform.currentX, platform.currentY, cameraX, viewHalfWidth);
        const scale = 1 + Math.sin(screenTime * 2 + platform.data.phase) * 0.02;
        this.tempScale.set(scale, 1, 1);
        platform.node.setScale(this.tempScale);
        platform.node.active = true;
      });

      this.renderSorted(
        this.hazardViews,
        this.hazardXs,
        camLeft - this.hazardHalfWidth,
        camRight + this.hazardHalfWidth,
        (hazard) => {
          this.positionWorldNode(hazard.node, hazard.data.x, hazard.data.y, cameraX, viewHalfWidth);
          hazard.node.active = true;
        },
        this.hazardRange,
      );

      this.movingHazardViews.forEach((hazard) => {
        this.positionWorldNode(hazard.node, hazard.currentX, hazard.currentY, cameraX, viewHalfWidth);
        hazard.node.active = true;
      });

      this.renderSorted(
        this.starViews,
        this.starXs,
        camLeft - 20,
        camRight + 20,
        (star, index) => {
          if (star.data.collected) {
            star.node.active = false;
            return;
          }
          const bob = Math.sin(levelTimer * 4 + index) * 7;
          const scale = 1 + Math.sin(levelTimer * 5 + index) * 0.1;
          this.positionWorldNode(star.node, star.data.x, star.data.y + bob, cameraX, viewHalfWidth);
          this.tempScale.set(scale, scale, 1);
          star.node.setScale(this.tempScale);
          star.node.active = true;
        },
        this.starRange,
      );
    }

    if (this.goalNode) {
      // 终点是过关目标，始终在可视范围附近，不做剔除
      const flagOffset = Math.sin(levelTimer * 2.8) * 8;
      this.positionWorldNode(this.goalNode, level.goalX, level.goalY + flagOffset, cameraX, viewHalfWidth);
      this.goalNode.active = true;
    }

    if (this.playerNode) {
      this.positionWorldNode(this.playerNode, player.x, player.y, cameraX, viewHalfWidth);
      this.playerNode.active = true;
    }

    this.renderMsTotal += performance.now() - rStart;
    this.renderFrameCount += 1;
  }

  /** 压测统计读取：每帧 render 平均耗时（ms） */
  getRenderPerf(): { avgMs: number; frames: number } {
    return {
      avgMs: this.renderFrameCount > 0 ? this.renderMsTotal / this.renderFrameCount : 0,
      frames: this.renderFrameCount,
    };
  }

  /**
   * 二分可视区间渲染：
   * 1. lowerBound/upperBound 定位 [camLeft, camRight] 内的索引区间（O(log n)）；
   * 2. 只对该区间内对象执行 onUpdate（位置/缩放/激活，k≈可视对象数）；
   * 3. 通过记录上一帧区间，把"移出屏幕"的对象关闭（只处理差集，静止时零额外调用）。
   * 相比优化前每帧全量遍历+逐个 isVisible，每帧开销由 O(n) 降为 O(log n + k)。
   */
  private renderSorted<T extends { node: Node }>(
    views: T[],
    xs: number[],
    camLeft: number,
    camRight: number,
    onUpdate: (view: T, index: number) => void,
    range: { start: number; end: number },
  ) {
    const start = lowerBound(xs, camLeft);
    const end = upperBound(xs, camRight);
    const oStart = range.start;
    const oEnd = range.end;
    // 上一帧激活、本次移出区间：关闭
    for (let i = oStart; i < oEnd && i < start; i++) {
      views[i].node.active = false;
    }
    for (let i = Math.max(oStart, end); i < oEnd; i++) {
      views[i].node.active = false;
    }
    // 本次区间内：更新位置并激活
    for (let i = start; i < end; i++) {
      onUpdate(views[i], i);
    }
    range.start = start;
    range.end = end;
  }

  /** 可视剔除：世界坐标转屏幕坐标后判断是否在相机可视范围（含边距）内 */
  private isVisible(worldX: number, cameraX: number, viewHalfWidth: number): boolean {
    const screenX = worldX - cameraX - viewHalfWidth;
    return screenX > -viewHalfWidth - CULL_MARGIN && screenX < viewHalfWidth + CULL_MARGIN;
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
