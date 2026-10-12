import { _decorator, assetManager, AudioClip, AudioSource, Component, Node } from 'cc';

const { ccclass } = _decorator;

/**
 * 三个音效的 uuid（assets/bgm/ 下的 mp3，已导入）。
 * 用 uuid 通过 assetManager 直接加载，不依赖 resources 目录位置。
 */
export const AUDIO_CLIPS = {
  bgm: 'f8f427c1-9519-4395-9ca1-8c1a78405b41',
  click: '9d699b7d-90ab-4f81-9bfc-61ce94645d6c',
  jump: '5fb57751-d61c-4085-b3a5-bd67857119a6',
} as const;

export type AudioKey = keyof typeof AUDIO_CLIPS;

/**
 * 音频管理组件：挂到任意场景根节点上即可。
 * - 自动创建两个 AudioSource（BGM 循环、音效一次性）
 * - 按 uuid 加载三个音效（点击 / 跳跃 / 背景音乐）
 * - 播放受 BGM / 音效开关控制（来自存档设置）
 */
@ccclass('AudioManager')
export class AudioManager extends Component {
  private bgmSource: AudioSource | null = null;
  private sfxSource: AudioSource | null = null;
  private clips: Partial<Record<AudioKey, AudioClip>> = {};
  private bgmEnabled = true;
  private sfxEnabled = true;

  onLoad() {
    const bgmNode = new Node('BgmSource');
    bgmNode.layer = this.node.layer;
    this.node.addChild(bgmNode);
    this.bgmSource = bgmNode.addComponent(AudioSource);
    this.bgmSource.loop = true;
    this.bgmSource.volume = 0.5;

    const sfxNode = new Node('SfxSource');
    sfxNode.layer = this.node.layer;
    this.node.addChild(sfxNode);
    this.sfxSource = sfxNode.addComponent(AudioSource);
    this.sfxSource.volume = 0.8;
  }

  /** 传入存档里的开关状态；加载完成后自动起播 BGM */
  init(bgmEnabled: boolean, sfxEnabled: boolean) {
    this.bgmEnabled = bgmEnabled;
    this.sfxEnabled = sfxEnabled;
    this.loadAll(() => this.playBgm());
  }

  private loadAll(cb: () => void) {
    const keys = Object.keys(AUDIO_CLIPS) as AudioKey[];
    let pending = keys.length;
    let done = false;
    for (const key of keys) {
      assetManager.loadAny({ uuid: AUDIO_CLIPS[key] }, AudioClip, (err, clip) => {
        if (!err && clip) {
          this.clips[key] = clip as AudioClip;
        }
        pending -= 1;
        if (pending <= 0 && !done) {
          done = true;
          cb();
        }
      });
    }
  }

  playBgm() {
    if (this.bgmEnabled && this.bgmSource && this.clips.bgm && !this.bgmSource.playing) {
      this.bgmSource.clip = this.clips.bgm;
      this.bgmSource.play();
    }
  }

  stopBgm() {
    if (this.bgmSource && this.bgmSource.playing) {
      this.bgmSource.stop();
    }
  }

  setBgmEnabled(on: boolean) {
    this.bgmEnabled = on;
    if (on) {
      this.playBgm();
    } else {
      this.stopBgm();
    }
  }

  setSfxEnabled(on: boolean) {
    this.sfxEnabled = on;
  }

  playClick() {
    // 浏览器自动播放策略：无用户手势时 play() 会被拦截，
    // 首次点击（用户手势）时顺带补播 BGM。
    this.playBgm();
    if (this.sfxEnabled && this.sfxSource && this.clips.click) {
      this.sfxSource.playOneShot(this.clips.click, 0.7);
    }
  }

  playJump() {
    this.playBgm();
    if (this.sfxEnabled && this.sfxSource && this.clips.jump) {
      this.sfxSource.playOneShot(this.clips.jump, 0.9);
    }
  }
}
