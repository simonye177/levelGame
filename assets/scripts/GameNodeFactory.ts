import { Color, instantiate, Label, Node, Prefab, resources, UIOpacity, UITransform, Vec3 } from 'cc';
import { DESIGN_HEIGHT, DESIGN_WIDTH, UI_LAYER } from './GameTypes';

/**
 * 预制体路径（assets/resources/prefabs/）。
 * 所有美术资源（背景、白云、平台、移动平台、倒刺、星星、终点、角色、按钮、弹窗）
 * 都已做成预制体并在编辑器里直接引用贴图，运行时不再加载任何 PNG / SpriteFrame，
 * 只加载预制体本体（直接资源，稳定可用），因此不存在“贴图加载不上”的问题。
 */
const PREFAB_PATHS = {
  sky: 'prefabs/Sky',
  cloud: 'prefabs/Cloud',
  platform: 'prefabs/Platform',
  hazard: 'prefabs/Hazard',
  star: 'prefabs/Star',
  goal: 'prefabs/Goal',
  player: 'prefabs/Player',
  jumpButton: 'prefabs/JumpButton',
  buttonPrimary: 'prefabs/ButtonPrimary',
  buttonSecondary: 'prefabs/ButtonSecondary',
  panel: 'prefabs/Panel',
  panelSuccess: 'prefabs/PanelSuccess',
  panelFail: 'prefabs/PanelFail',
} as const;

export type PrefabKey = keyof typeof PREFAB_PATHS;

export class GameNodeFactory {
  private readonly prefabCache = new Map<PrefabKey, Prefab>();

  constructor(private readonly parent: Node) {}

  /** 一次性并行预加载全部预制体；全部成功后才能开始建场景 */
  preload(): Promise<void> {
    const keys = Object.keys(PREFAB_PATHS) as PrefabKey[];
    return Promise.all(
      keys.map(
        (key) =>
          new Promise<void>((resolve, reject) => {
            resources.load(PREFAB_PATHS[key], Prefab, (error, prefab) => {
              if (error || !prefab) {
                reject(new Error(`预制体加载失败: ${PREFAB_PATHS[key]}（${error?.message ?? '未知错误'}）`));
                return;
              }
              this.prefabCache.set(key, prefab);
              resolve();
            });
          }),
      ),
    ).then(() => undefined);
  }

  /** 实例化预制体：position/尺寸不传时完全保留预制体里的布局（编辑器可调），传了则覆盖 */
  spawn(key: PrefabKey, parent: Node, name: string, position?: Vec3, width?: number, height?: number): Node {
    const prefab = this.prefabCache.get(key);
    if (!prefab) {
      throw new Error(`预制体未加载: ${key}（请确认 preload() 已成功）`);
    }
    const node = instantiate(prefab);
    node.name = name;
    node.layer = UI_LAYER;
    if (position) {
      node.setPosition(position);
    }
    if (width && height) {
      const transform = node.getComponent(UITransform)!;
      transform.setContentSize(width, height);
    }
    parent.addChild(node);
    return node;
  }

  createLayer(name: string): Node {
    const node = new Node(name);
    node.layer = UI_LAYER;
    const transform = node.addComponent(UITransform);
    transform.setContentSize(DESIGN_WIDTH, DESIGN_HEIGHT);
    this.parent.addChild(node);
    return node;
  }

  createText(parent: Node, text: string, fontSize: number, position: Vec3, color: Color, align: 'center' | 'left' = 'center'): Label {
    const node = new Node('Text');
    node.layer = UI_LAYER;
    node.setPosition(position);
    const transform = node.addComponent(UITransform);
    transform.setContentSize(760, fontSize + 14);
    node.addComponent(UIOpacity);
    const label = node.addComponent(Label);
    label.string = text;
    label.fontSize = fontSize;
    label.lineHeight = fontSize + 8;
    label.color = color;
    label.horizontalAlign = align === 'left' ? 0 : 1;
    parent.addChild(node);
    return label;
  }

  /** 按钮 = 预制体皮肤 + 文字；触摸反馈与点击回调由 GameSceneController.bindButton 统一绑定 */
  createButton(
    parent: Node,
    name: string,
    text: string,
    position: Vec3,
    width: number,
    height: number,
    key: PrefabKey,
    fontSize = 18,
  ): Node {
    const node = this.spawn(key, parent, name, position, width, height);
    const label = this.createText(node, text, fontSize, new Vec3(0, 0, 0), this.rgb([245, 248, 255]));
    label.node.name = 'Label';
    return node;
  }

  /** 弹窗面板 = 预制体皮肤，初始可控制显隐；不传 position/尺寸时保留预制体内布局 */
  createPanel(parent: Node, name: string, key: PrefabKey, active = true, position?: Vec3, width?: number, height?: number): Node {
    const node = this.spawn(key, parent, name, position, width, height);
    node.active = active;
    return node;
  }

  clearChildren(node: Node | null) {
    if (!node) {
      return;
    }
    const children = [...node.children];
    children.forEach((child) => child.destroy());
  }

  rgb(values: [number, number, number]): Color {
    return new Color(values[0], values[1], values[2], 255);
  }

  withAlpha(color: Color, alpha: number): Color {
    return new Color(color.r, color.g, color.b, alpha);
  }
}
