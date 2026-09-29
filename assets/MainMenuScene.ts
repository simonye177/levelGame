import { _decorator, Color, Component, Label, Node, Sprite, SpriteFrame, UITransform, director, resources } from 'cc';
import { ProgressStore } from './game/ProgressStore';
import { SELECTED_LEVEL_KEY } from './game/GameTypes';

const { ccclass } = _decorator;

@ccclass('MainMenuScene')
export class MainMenuScene extends Component {
  private readonly progressStore = new ProgressStore();

  onLoad() {
    this.loadGeneratedMenuBackdrop();
    // 主菜单的四个交互节点共用新按钮皮肤，Label 继续保留动态文案。
    this.loadGeneratedButtonArt('StartButton', 'art/button-primary');
    this.loadGeneratedButtonArt('SelectButton', 'art/button-primary');
    this.loadGeneratedButtonArt('BgmButton', 'art/button-secondary');
    this.loadGeneratedButtonArt('SfxButton', 'art/button-secondary');
    const progress = this.progressStore.load();

    this.setLabelText('ProgressLabel', `当前进度：已解锁 ${progress.unlockedLevel} / 6 关`);
    this.setLabelText('BgmLabel', `BGM：${progress.bgmEnabled ? '开' : '关'}`);
    this.setLabelText('SfxLabel', `音效：${progress.sfxEnabled ? '开' : '关'}`);

    this.bindButton('StartButton', () => {
      localStorage.setItem(SELECTED_LEVEL_KEY, String(Math.max(0, progress.unlockedLevel - 1)));
      director.loadScene('Game');
    });

    this.bindButton('SelectButton', () => {
      director.loadScene('LevelSelect');
    });

    this.bindButton('BgmButton', () => {
      progress.bgmEnabled = !progress.bgmEnabled;
      this.progressStore.save(progress);
      this.setLabelText('BgmLabel', `BGM：${progress.bgmEnabled ? '开' : '关'}`);
    });

    this.bindButton('SfxButton', () => {
      progress.sfxEnabled = !progress.sfxEnabled;
      this.progressStore.save(progress);
      this.setLabelText('SfxLabel', `音效：${progress.sfxEnabled ? '开' : '关'}`);
    });
  }

  private loadGeneratedMenuBackdrop() {
    const panel = this.findNode('BackgroundPanel');
    const sprite = panel?.getComponent(Sprite);
    if (!sprite) {
      return;
    }
    // 让新背景覆盖整个菜单画布，避免旧 920x600 资源尺寸留下黑边。
    panel.getComponent(UITransform)?.setContentSize(1280, 720);
    resources.load('art/menu-bg/spriteFrame', SpriteFrame, (error, frame) => {
      if (!error && frame && sprite.isValid) {
        // 先设 CUSTOM 再赋帧，避免节点被重置成 PNG 原图尺寸
        sprite.sizeMode = Sprite.SizeMode.CUSTOM;
        sprite.spriteFrame = frame;
        // 背景节点原本带有旧蓝色染色，换图后恢复白色以保留夜景的完整层次。
        sprite.color = new Color(255, 255, 255, 255);
      }
    });
  }

  private loadGeneratedButtonArt(name: string, resourcePath: string) {
    const node = this.findNode(name);
    const sprite = node?.getComponent(Sprite);
    if (!sprite) {
      return;
    }
    resources.load(`${resourcePath}/spriteFrame`, SpriteFrame, (error, frame) => {
      if (error || !frame || !sprite.isValid) {
        return;
      }
      // 先设 CUSTOM 再赋帧，避免节点被重置成 PNG 原图尺寸
      sprite.sizeMode = Sprite.SizeMode.CUSTOM;
      sprite.spriteFrame = frame;
      // 清除场景里旧按钮的蓝色染色，保留生成贴图的原始配色。
      sprite.color = new Color(255, 255, 255, 255);
    });
  }

  private bindButton(name: string, handler: () => void) {
    const node = this.node.getChildByName(name);
    if (!node) {
      return;
    }

    node.on(Node.EventType.TOUCH_START, () => node.setScale(0.97, 0.97, 1), this);
    node.on(Node.EventType.TOUCH_CANCEL, () => node.setScale(1, 1, 1), this);
    node.on(Node.EventType.TOUCH_END, () => {
      node.setScale(1, 1, 1);
      handler();
    }, this);
  }

  private setLabelText(name: string, text: string) {
    const labelNode = this.findNode(name);
    const label = labelNode?.getComponent(Label);
    if (label) {
      label.string = text;
    }
  }

  private findNode(name: string): Node | null {
    const direct = this.node.getChildByName(name);
    if (direct) {
      return direct;
    }

    const queue = [...this.node.children];
    while (queue.length) {
      const current = queue.shift()!;
      if (current.name === name) {
        return current;
      }
      queue.push(...current.children);
    }
    return null;
  }
}
