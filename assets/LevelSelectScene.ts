import { _decorator, Color, Component, Label, Node, Sprite, SpriteFrame, UITransform, Vec3, director, resources } from 'cc';
import { AudioManager } from './scripts/AudioManager';
import { loadLevels } from './scripts/GameData';
import { ProgressStore } from './scripts/ProgressStore';
import { SELECTED_LEVEL_KEY, UI_LAYER, type LevelData, type ProgressData } from './scripts/GameTypes';

const { ccclass } = _decorator;

@ccclass('LevelSelectScene')
export class LevelSelectScene extends Component {
  private levels: LevelData[] = [];
  private readonly progressStore = new ProgressStore();
  private audio!: AudioManager;

  onLoad() {
    this.loadGeneratedBackdrop();
    const progress = this.progressStore.load();

    this.audio = this.getComponent(AudioManager) ?? this.addComponent(AudioManager);
    this.audio.init(progress.bgmEnabled, progress.sfxEnabled);

    // 关卡配置从 JSON 异步加载后再构建关卡按钮
    void this.buildLevelButtons(progress);

    const backButton = this.node.getChildByName('BackButton');
    if (backButton) {
      this.loadButtonArt(backButton, 'art/button-secondary');
      this.bindButton(backButton, () => director.loadScene('main'));
    }
  }

  private async buildLevelButtons(progress: ProgressData) {
    this.levels = await loadLevels();
    for (let index = 0; index < this.levels.length; index++) {
      const level = this.levels[index];
      const unlocked = index + 1 <= progress.unlockedLevel;
      const bestStars = progress.bestStars[index] || 0;
      const bestTime = progress.bestTimes[index] || 0;
      const button = this.node.getChildByName(`LevelButton${index + 1}`);
      const labelNode = button?.getChildByName('Label');
      const label = labelNode?.getComponent(Label);
      const sprite = button?.getComponent(Sprite);
      // 卡片中心是留白区域，扩大文字盒并降低字号，保证关卡名、星级和时间分行舒展。
      labelNode?.getComponent(UITransform)?.setContentSize(172, 76);
      if (label) {
        label.fontSize = 15;
        label.lineHeight = 19;
        label.horizontalAlign = 1;
        label.verticalAlign = 1;
      }
      if (label) {
        label.string = unlocked
          ? `第 ${level.id} 关\n${level.name}\n${'★'.repeat(bestStars)}${'☆'.repeat(3 - bestStars)} ${bestTime > 0 ? `${bestTime.toFixed(1)}s` : ''}`.trim()
          : `第 ${level.id} 关\n未解锁\n完成上一关后开启`;
      }
      if (button && sprite) {
        // 解锁状态通过两套 PNG 卡片表达，避免再用颜色覆盖生成的纹理细节。
        this.loadButtonArt(button, unlocked ? 'art/level-card' : 'art/level-card-locked', label ?? null, unlocked);
      }
      if (button) {
        this.bindButton(button, () => {
          if (!unlocked) {
            return;
          }
          localStorage.setItem(SELECTED_LEVEL_KEY, String(index));
          director.loadScene('Game');
        });
      }
    }
  }

  private loadButtonArt(node: Node, resourcePath: string, label?: Label | null, unlocked?: boolean) {
    const sprite = node.getComponent(Sprite);
    if (!sprite) {
      return;
    }
    resources.load(`${resourcePath}/spriteFrame`, SpriteFrame, (error, frame) => {
      if (error || !frame || !node.isValid) {
        return;
      }
      // 先设 CUSTOM 再赋帧，避免节点被重置成 PNG 原图尺寸
      sprite.sizeMode = Sprite.SizeMode.CUSTOM;
      sprite.spriteFrame = frame;
      // 清除旧场景颜色，保证生成贴图的云石边框和锁定色调可见。
      sprite.color = new Color(255, 255, 255, 255);
      // 亮色解锁卡上白字看不清：解锁卡文字换深棕，锁定卡保持白字。
      if (label && unlocked !== undefined) {
        label.color = unlocked
          ? new Color(84, 55, 32, 255)
          : new Color(255, 255, 255, 255);
      }
    });
  }

  private loadGeneratedBackdrop() {
    const backdrop = new Node('GeneratedBackdrop');
    backdrop.layer = UI_LAYER;
    backdrop.setPosition(Vec3.ZERO);
    const transform = backdrop.addComponent(UITransform);
    // 选关背景铺满 1280x720 画布，卡片区域保留足够留白。
    transform.setContentSize(1280, 720);
    const sprite = backdrop.addComponent(Sprite);
    sprite.sizeMode = Sprite.SizeMode.CUSTOM;
    this.node.addChild(backdrop);
    backdrop.setSiblingIndex(0);
    resources.load('art/menu-bg/spriteFrame', SpriteFrame, (error, frame) => {
      if (!error && frame && backdrop.isValid) {
        sprite.spriteFrame = frame;
      }
    });
  }

  private bindButton(node: Node, handler: () => void) {
    node.on(Node.EventType.TOUCH_START, () => node.setScale(0.97, 0.97, 1), this);
    node.on(Node.EventType.TOUCH_CANCEL, () => node.setScale(1, 1, 1), this);
    node.on(Node.EventType.TOUCH_END, () => {
      node.setScale(1, 1, 1);
      this.audio?.playClick();
      handler();
    }, this);
  }
}
