import { Node, UIOpacity, UITransform, Vec3, view } from 'cc';
import { DESIGN_HEIGHT, type FloatingCloud, type Palette, type ScreenName } from './GameTypes';
import { GameNodeFactory } from './GameNodeFactory';

/**
 * 背景渲染器：天空使用游戏背景预制体（新夜景 PNG），白云使用云朵预制体。
 * 不再有 Graphics 兜底，山峦/地形/星点已包含在背景贴图里。
 * 背景跟随可视尺寸铺满整个屏幕（FIXED_HEIGHT 下宽度随屏幕比例变化），
 * 任何屏幕比例都不会出现 letterbox 漏底。
 */
export class BackgroundRenderer {
  private clouds: FloatingCloud[] = [];
  private skyNode: Node | null = null;

  constructor(
    private readonly root: Node,
    private readonly factory: GameNodeFactory,
  ) {}

  buildBackground(palette: Palette) {
    this.factory.clearChildren(this.root);
    this.clouds = [];

    // 背景：使用 game-bg 预制体，尺寸随时跟随可视区域（铺满全屏，含非 16:10 屏幕的左右延伸）
    this.skyNode = this.factory.spawn('sky', this.root, 'Sky', new Vec3(0, 0, 0), DESIGN_HEIGHT * 1.5, DESIGN_HEIGHT);
    this.resizeToView();

    const viewWidth = view.getVisibleSize().width;
    const halfWidth = viewWidth * 0.5;
    for (let i = 0; i < 5; i++) {
      const x = -halfWidth + 80 + i * ((viewWidth - 160) / 4);
      const y = 150 - (i % 2) * 60;
      const cloud = this.factory.spawn('cloud', this.root, `Cloud${i}`, new Vec3(x, y, 0), 160, 90);
      this.clouds.push({
        node: cloud,
        x,
        y,
        speed: 16 + i * 4,
        width: 110 + i * 18,
      });
    }
  }

  /** 每帧跟随可视尺寸，保证背景铺满整个屏幕（宽度随 FIXED_HEIGHT 自适应变化） */
  resizeToView() {
    if (!this.skyNode) {
      return;
    }
    const visibleSize = view.getVisibleSize();
    const transform = this.skyNode.getComponent(UITransform);
    if (transform && (transform.width !== visibleSize.width || transform.height !== visibleSize.height)) {
      transform.setContentSize(visibleSize.width, visibleSize.height);
    }
  }

  updateClouds(dt: number) {
    const halfWidth = view.getVisibleSize().width * 0.5;
    this.clouds.forEach((cloud) => {
      cloud.x += cloud.speed * dt;
      if (cloud.x > halfWidth + cloud.width) {
        cloud.x = -halfWidth - cloud.width;
      }
      cloud.node.setPosition(cloud.x, cloud.y, 0);
    });
  }

  updateMenuNotice(labelNode: Node | null, screen: ScreenName, screenTime: number) {
    if (!labelNode || (screen !== 'menu' && screen !== 'select')) {
      return;
    }

    const alpha = 200 + Math.sin(screenTime * 2) * 40;
    const opacity = labelNode.getComponent(UIOpacity);
    if (opacity) {
      opacity.opacity = Math.floor(alpha);
    }
  }
}

