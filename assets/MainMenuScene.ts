import { _decorator, Color, Component, Label, Node, Sprite, SpriteFrame, UITransform, director, resources } from 'cc';
import { AudioManager } from './scripts/AudioManager';
import { ProgressStore } from './scripts/ProgressStore';
import { SELECTED_LEVEL_KEY } from './scripts/GameTypes';

const { ccclass } = _decorator;

@ccclass('MainMenuScene')
export class MainMenuScene extends Component {
  private readonly progressStore = new ProgressStore();
  private audio!: AudioManager;

  onLoad() {
    this.loadGeneratedMenuBackdrop();
    // 主菜单的四个交互节点共用新按钮皮肤，Label 继续保留动态文案。
    this.loadGeneratedButtonArt('StartButton', 'art/button-primary');
    this.loadGeneratedButtonArt('SelectButton', 'art/button-primary');
    this.loadGeneratedButtonArt('BgmButton', 'art/button-secondary');
    this.loadGeneratedButtonArt('SfxButton', 'art/button-secondary');
    const progress = this.progressStore.load();

    this.audio = this.getComponent(AudioManager) ?? this.addComponent(AudioManager);
    this.audio.init(progress.bgmEnabled, progress.sfxEnabled);

    const persistenceTip = this.progressStore.persistent ? '' : '（隐私模式，进度不会保存）';
    this.setLabelText('ProgressLabel', `当前进度：已解锁 ${progress.unlockedLevel} / 6 关${persistenceTip}`);
    this.setButtonText('BgmButton', `BGM：${progress.bgmEnabled ? '开' : '关'}`);
    this.setButtonText('SfxButton', `音效：${progress.sfxEnabled ? '开' : '关'}`);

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
      this.setButtonText('BgmButton', `BGM：${progress.bgmEnabled ? '开' : '关'}`);
      this.audio.setBgmEnabled(progress.bgmEnabled);
    });

    this.bindButton('SfxButton', () => {
      progress.sfxEnabled = !progress.sfxEnabled;
      this.progressStore.save(progress);
      this.setButtonText('SfxButton', `音效：${progress.sfxEnabled ? '开' : '关'}`);
      this.audio.setSfxEnabled(progress.sfxEnabled);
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
      this.audio?.playClick();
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

  /** 更新按钮皮肤节点里的 Label 子节点（BGM/音效开关等按钮文字） */
  private setButtonText(buttonName: string, text: string) {
    const button = this.node.getChildByName(buttonName);
    const label = button?.getChildByName('Label')?.getComponent(Label);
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
