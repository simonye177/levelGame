import { _decorator, Color, Component, EventKeyboard, Input, KeyCode, Label, Node, ResolutionPolicy, UITransform, Vec3, director, input, view } from 'cc';
import { EDITOR } from 'cc/env';
import { BackgroundRenderer } from './game/BackgroundRenderer';
import { createDefaultProgress, createLevels, createPlayerState } from './game/GameData';
import { GameNodeFactory, type PrefabKey } from './game/GameNodeFactory';
import { ProgressStore } from './game/ProgressStore';
import { DESIGN_HEIGHT, DESIGN_WIDTH, SELECTED_LEVEL_KEY, type LevelData, type PlayerState, type ProgressData, type RectItem, type ScreenName } from './game/GameTypes';
import { WorldRenderer } from './game/WorldRenderer';

const { ccclass } = _decorator;

@ccclass('GameSceneController')
export class GameSceneController extends Component {
  private readonly levels = createLevels();
  private readonly progressStore = new ProgressStore();

  private factory!: GameNodeFactory;
  private backgroundRenderer!: BackgroundRenderer;
  private worldRenderer!: WorldRenderer;

  private progress: ProgressData = createDefaultProgress();
  private screen: ScreenName = 'countdown';
  private screenTime = 0;
  private currentLevelIndex = 0;
  private currentLevel!: LevelData;
  private player: PlayerState = createPlayerState();
  private levelTimer = 0;
  private countdown = 3;
  private cameraX = 0;
  private levelFinished = false;
  private collectedStars = 0;
  private totalStars = 0;
  private fpsAccumulator = 0;
  private fpsFrameCount = 0;
  private averageFps = 60;
  private ready = false;

  private backgroundRoot!: Node;
  private worldRoot!: Node;
  private hudRoot!: Node;
  private touchRoot!: Node;
  private overlayRoot!: Node;

  onLoad() {
    if (EDITOR) {
      return;
    }
    // FIXED_HEIGHT：高度恒为设计高度撑满屏幕，宽度随屏幕比例自适应，
    // 配合背景跟随可视尺寸铺满，任何屏幕比例下都不会出现 letterbox 漏底。
    view.setDesignResolutionSize(DESIGN_WIDTH, DESIGN_HEIGHT, ResolutionPolicy.FIXED_HEIGHT);
    this.factory = new GameNodeFactory(this.node);
    this.backgroundRoot = this.requireNode('BackgroundRoot');
    this.worldRoot = this.requireNode('WorldRoot');
    this.hudRoot = this.requireNode('HudRoot');
    this.touchRoot = this.requireNode('TouchRoot');
    this.overlayRoot = this.requireNode('OverlayRoot');
    void this.initialize();
  }

  /**
   * 先并行预加载全部预制体（美术资源已固化在预制体里，不再有运行时贴图加载），
   * 全部成功后再搭场景；失败则只显示编辑器预览节点，绝不崩溃。
   */
  private async initialize() {
    try {
      await this.factory.preload();
      this.ensureRuntimeNodes();

      this.backgroundRenderer = new BackgroundRenderer(this.backgroundRoot, this.factory);
      this.worldRenderer = new WorldRenderer(this.worldRoot, this.factory);
      this.progress = this.progressStore.load();

      this.bindStaticButtons();
      this.setupLevel();

      input.on(Input.EventType.KEY_DOWN, this.onKeyDown, this);
      this.ready = true;
    } catch (error) {
      console.error('[GameSceneController] 预制体预加载失败，游戏未启动：', error);
    }
  }

  onDestroy() {
    if (EDITOR) {
      return;
    }
    input.off(Input.EventType.KEY_DOWN, this.onKeyDown, this);
  }

  update(dt: number) {
    if (EDITOR || !this.ready) {
      return;
    }
    this.screenTime += dt;
    this.updateAverageFps(dt);
    this.backgroundRenderer.resizeToView();
    this.backgroundRenderer.updateClouds(dt);
    this.worldRenderer.updateParticles(dt, this.cameraX);

    if (this.screen === 'countdown') {
      this.updateCountdown(dt);
    } else if (this.screen === 'playing') {
      this.updateGameplay(dt);
    }

    this.updateHud();
    this.renderWorld();
  }

  private setupLevel() {
    const selectedIndex = Number(localStorage.getItem(SELECTED_LEVEL_KEY) || Math.max(0, this.progress.unlockedLevel - 1));
    this.currentLevelIndex = this.clamp(selectedIndex, 0, this.levels.length - 1);
    this.currentLevel = this.levels[this.currentLevelIndex];
    this.player = createPlayerState();
    this.player.x = this.currentLevel.startX;
    this.player.y = this.currentLevel.startY;
    this.levelTimer = 0;
    this.countdown = 3;
    this.cameraX = 0;
    this.levelFinished = false;
    this.collectedStars = 0;
    this.totalStars = this.currentLevel.stars.length;
    this.screen = 'countdown';
    this.screenTime = 0;

    this.backgroundRenderer.buildBackground(this.currentLevel.palette);
    this.worldRenderer.build(this.currentLevel);

    this.hideOverlayPanels();
    this.requireNode('CountdownLabel').active = true;
    this.setLabel('CountdownLabel', '3');
    this.setLabel('TipLabel', this.currentLevel.hint);
  }

  private bindStaticButtons() {
    this.bindButton('PauseButton', () => this.pauseGame());
    // BGM/SFX 按钮已移除，上方 UI 只保留暂停按钮。
    this.bindButton('JumpButton', () => this.tryJump());

    this.bindButton('PauseResumeButton', () => this.resumeGame());
    this.bindButton('PauseRestartButton', () => this.reloadCurrentLevel());
    this.bindButton('PauseSelectButton', () => director.loadScene('LevelSelect'));

    this.bindButton('SuccessNextButton', () => {
      const nextIndex = Math.min(this.levels.length - 1, this.currentLevelIndex + 1);
      localStorage.setItem(SELECTED_LEVEL_KEY, String(nextIndex));
      if (this.currentLevelIndex < this.levels.length - 1) {
        director.loadScene('Game');
      } else {
        director.loadScene('main');
      }
    });
    this.bindButton('SuccessRetryButton', () => this.reloadCurrentLevel());
    this.bindButton('SuccessMenuButton', () => director.loadScene('main'));

    this.bindButton('FailRetryButton', () => this.reloadCurrentLevel());
    this.bindButton('FailSelectButton', () => director.loadScene('LevelSelect'));
  }

  private ensureRuntimeNodes() {
    // 上方 UI 只保留暂停按钮：节点已放进 Game.scene（HudRoot 下），编辑器里可直接调位置。
    // BGM/SFX 按钮已移除。
    this.ensureButtonNode(this.hudRoot, 'PauseButton', '暂停', new Vec3(420, 280, 0), 92, 40, 'buttonSecondary');

    // 触摸端跳跃按钮：用 jump-button 预制体替换场景里的占位节点
    const jumpButton = this.findNodeIn(this.touchRoot, 'JumpButton');
    if (jumpButton) {
      const position = jumpButton.position;
      jumpButton.removeFromParent();
      jumpButton.destroy();
      this.factory.spawn('jumpButton', this.touchRoot, 'JumpButton', new Vec3(position.x, position.y, 0), 112, 112);
    }

    this.ensureTextNode(this.overlayRoot, 'CountdownLabel', '3', 42, new Vec3(0, 180, 0), [255, 246, 196], true);

    const pausePanel = this.ensurePanelNode(this.overlayRoot, 'PausePanel', 420, 280, new Vec3(0, 0, 0), 'panel', false);
    this.ensureTextNode(pausePanel, 'PauseTitle', '游戏暂停', 24, new Vec3(0, 92, 0), [245, 247, 255], true, true);
    this.ensureTextNode(pausePanel, 'PauseStatsLabel', '当前时间 0.0 s\n平均帧率 60 FPS', 18, new Vec3(0, 28, 0), [200, 210, 235], true);
    this.ensureButtonNode(pausePanel, 'PauseResumeButton', '继续', new Vec3(0, -40, 0), 180, 42, 'buttonPrimary');
    this.ensureButtonNode(pausePanel, 'PauseRestartButton', '重开', new Vec3(0, -88, 0), 180, 42, 'buttonPrimary');
    this.ensureButtonNode(pausePanel, 'PauseSelectButton', '选关', new Vec3(0, -136, 0), 180, 42, 'buttonPrimary');

    // 结束弹窗是完整预制体（面板+标题+统计+按钮都在预制体里，编辑器可直接调位置/布局），
    // 运行时只实例化并更新文字，不再动态创建任何弹窗内容。
    this.ensurePanelNode(this.overlayRoot, 'SuccessPanel', 420, 300, undefined, 'panelSuccess', false);
    this.ensurePanelNode(this.overlayRoot, 'FailPanel', 420, 260, undefined, 'panelFail', false);
  }

  private ensurePanelNode(parent: Node, name: string, width: number, height: number, position: Vec3 | undefined, key: PrefabKey, active: boolean): Node {
    const existing = this.findNodeIn(parent, name);
    if (existing) {
      existing.active = active;
      return existing;
    }
    return this.factory.createPanel(parent, name, key, active, position, width, height);
  }

  private ensureButtonNode(parent: Node, name: string, text: string, position: Vec3, width: number, height: number, key: PrefabKey): Node {
    const existing = this.findNodeIn(parent, name);
    if (existing) {
      existing.active = true;
      const label = existing.getComponent(Label) ?? existing.getChildByName('Label')?.getComponent(Label);
      if (label) {
        label.string = text;
      }
      return existing;
    }
    return this.factory.createButton(parent, name, text, position, width, height, key, 18);
  }

  private ensureTextNode(
    parent: Node,
    name: string,
    text: string,
    fontSize: number,
    position: Vec3,
    color: [number, number, number],
    centered: boolean,
    bold = false,
  ): Label {
    const existing = this.findNodeIn(parent, name);
    if (existing) {
      const label = existing.getComponent(Label);
      if (label) {
        label.string = text;
      }
      return label!;
    }
    const label = this.factory.createText(parent, text, fontSize, position, this.factory.rgb(color), centered ? 'center' : 'left');
    label.node.name = name;
    label.isBold = bold;
    return label;
  }

  private updateCountdown(dt: number) {
    this.countdown -= dt;
    const countdownLabel = this.requireNode('CountdownLabel');
    countdownLabel.active = true;
    const display = Math.ceil(this.countdown);
    this.setLabel('CountdownLabel', display > 0 ? `${display}` : 'GO');
    const pulse = 1 + Math.max(0, 1 - (this.countdown % 1)) * 0.16;
    countdownLabel.setScale(pulse, pulse, 1);
    if (this.countdown <= -0.3) {
      this.screen = 'playing';
      this.screenTime = 0;
      countdownLabel.active = false;
    }
  }

  private updateGameplay(dt: number) {
    this.levelTimer += dt;
    this.worldRenderer.updateMovingObjects(this.levelTimer + Math.max(0, 3 - this.countdown));
    this.updatePlayer(dt);
    this.checkCollectibles();
    this.checkHazards();
    this.checkGoal();
  }

  private updatePlayer(dt: number) {
    const player = this.player;
    const playerNode = this.worldRenderer.getPlayerNode();
    player.prevX = player.x;
    player.prevY = player.y;

    const movingPlatforms = this.worldRenderer.getMovingPlatformViews();
    if (player.grounded && player.ridingPlatform >= 0) {
      const ride = movingPlatforms[player.ridingPlatform];
      if (ride) {
        player.x += ride.deltaX;
        player.y += ride.deltaY;
      }
    }

    player.grounded = false;
    player.ridingPlatform = -1;
    player.x += this.currentLevel.speed * dt;
    player.velocityY -= 1800 * dt;
    player.y += player.velocityY * dt;

    const staticPlatforms = this.worldRenderer.getPlatformViews();
    const platformList: RectItem[] = [
      ...staticPlatforms.map((platform) => platform.data),
      ...movingPlatforms.map((platform) => ({
        x: platform.currentX,
        y: platform.currentY,
        width: platform.data.width,
        height: platform.data.height,
      })),
    ];

    const previousBottom = player.prevY - player.height * 0.5;
    const currentBottom = player.y - player.height * 0.5;
    const left = player.x - player.width * 0.5 + 10;
    const right = player.x + player.width * 0.5 - 10;

    for (let i = 0; i < platformList.length; i++) {
      const platform = platformList[i];
      const platformLeft = platform.x - platform.width * 0.5;
      const platformRight = platform.x + platform.width * 0.5;
      const platformTop = platform.y + platform.height * 0.5;
      if (right > platformLeft && left < platformRight && player.velocityY <= 0 && previousBottom >= platformTop - 2 && currentBottom <= platformTop + 4) {
        player.y = platformTop + player.height * 0.5;
        player.velocityY = 0;
        player.grounded = true;
        player.jumpsUsed = 0;
        if (i >= staticPlatforms.length) {
          player.ridingPlatform = i - staticPlatforms.length;
        }
        break;
      }
    }

    if (player.y < -120) {
      this.finishLevel(false);
      return;
    }

    if (playerNode) {
      const squash = player.grounded ? 1 + Math.min(0.08, Math.abs(player.velocityY) * 0.00003) : 0.94;
      playerNode.setScale(1.04, squash, 1);
    }
  }

  private tryJump() {
    if (this.screen !== 'playing') {
      return;
    }
    if (this.player.jumpsUsed >= 2) {
      return;
    }

    this.player.jumpsUsed += 1;
    this.player.grounded = false;
    this.player.velocityY = this.player.jumpsUsed === 1 ? 760 : 700;
    this.worldRenderer.spawnBurst(this.player.x, this.player.y - 28, this.factory.rgb(this.currentLevel.palette.accent), 8, this.cameraX, this.viewHalfWidth());
  }

  private checkCollectibles() {
    this.worldRenderer.getStarViews().forEach((star) => {
      if (star.data.collected) {
        return;
      }
      const dx = this.player.x - star.data.x;
      const dy = this.player.y - star.data.y;
      if (dx * dx + dy * dy <= 42 * 42) {
        star.data.collected = true;
        star.node.active = false;
        this.collectedStars += 1;
        this.worldRenderer.spawnBurst(star.data.x, star.data.y, this.factory.rgb(this.currentLevel.palette.star), 10, this.cameraX, this.viewHalfWidth());
        this.setLabel('TipLabel', `已收集 ${this.collectedStars} / ${this.totalStars} 颗星星`);
      }
    });
  }

  private checkHazards() {
    const playerBox = this.getPlayerRect();
    for (const hazard of this.worldRenderer.getHazardViews()) {
      if (this.rectsOverlap(playerBox, hazard.data)) {
        this.finishLevel(false);
        return;
      }
    }
    for (const hazard of this.worldRenderer.getMovingHazardViews()) {
      if (this.rectsOverlap(playerBox, {
        x: hazard.currentX,
        y: hazard.currentY,
        width: hazard.data.width,
        height: hazard.data.height,
      })) {
        this.finishLevel(false);
        return;
      }
    }
  }

  private checkGoal() {
    const dx = Math.abs(this.player.x - this.currentLevel.goalX);
    const dy = Math.abs(this.player.y - this.currentLevel.goalY);
    if (dx < 44 && dy < 80) {
      this.finishLevel(true);
    }
  }

  private pauseGame() {
    if (this.screen !== 'playing') {
      return;
    }
    this.screen = 'paused';
    this.requireNode('PausePanel').active = true;
    this.setLabel('PauseStatsLabel', `当前时间 ${this.levelTimer.toFixed(1)} s\n平均帧率 ${this.averageFps.toFixed(1)} FPS`);
  }

  private resumeGame() {
    if (this.screen !== 'paused') {
      return;
    }
    this.screen = 'playing';
    this.requireNode('PausePanel').active = false;
  }

  private finishLevel(success: boolean) {
    if (this.levelFinished) {
      return;
    }

    this.levelFinished = true;

    if (success) {
      const starCount = this.calculateRank(this.currentLevel, this.collectedStars, this.levelTimer);
      this.progress.bestStars[this.currentLevelIndex] = Math.max(this.progress.bestStars[this.currentLevelIndex] || 0, starCount);
      const bestTime = this.progress.bestTimes[this.currentLevelIndex] || 0;
      if (bestTime <= 0 || this.levelTimer < bestTime) {
        this.progress.bestTimes[this.currentLevelIndex] = Number(this.levelTimer.toFixed(1));
      }
      this.progress.unlockedLevel = Math.min(6, Math.max(this.progress.unlockedLevel, this.currentLevelIndex + 2));
      this.persistProgress();

      this.screen = 'success';
      this.hideOverlayPanels();
      this.requireNode('SuccessPanel').active = true;
      this.setLabel('SuccessStarsLabel', `${'★'.repeat(starCount)}${'☆'.repeat(3 - starCount)}`);
      this.setLabel('SuccessStatsLabel', `用时 ${this.levelTimer.toFixed(1)} s\n收集 ${this.collectedStars} / ${this.totalStars}\n最佳 ${this.progress.bestTimes[this.currentLevelIndex].toFixed(1)} s`);
      return;
    }

    this.screen = 'fail';
    this.hideOverlayPanels();
    this.requireNode('FailPanel').active = true;
    this.setLabel('FailStatsLabel', `本次收集 ${this.collectedStars} / ${this.totalStars}\n坚持到 ${this.levelTimer.toFixed(1)} s`);
  }

  private renderWorld() {
    if (this.screen === 'success' || this.screen === 'fail' || this.screen === 'paused' || this.screen === 'playing' || this.screen === 'countdown') {
      const visibleSize = view.getVisibleSize();
      this.cameraX = this.clamp(this.player.x - 260, 0, Math.max(0, this.currentLevel.width - visibleSize.width));
      this.worldRenderer.render(this.currentLevel, this.player, this.cameraX, this.levelTimer, this.screenTime, visibleSize.width * 0.5);
    }
  }

  private updateHud() {
    this.setLabel('InfoLabel', `第 ${this.currentLevel.id} 关  ${this.currentLevel.name}\n时间 ${this.levelTimer.toFixed(1)} s  星星 ${this.collectedStars}/${this.totalStars}`);
    if (this.screen === 'playing' || this.screen === 'countdown') {
      this.setLabel('TipLabel', this.currentLevel.hint);
    } else if (this.screen === 'paused') {
      this.setLabel('TipLabel', '已暂停');
    }
  }

  private updateAverageFps(dt: number) {
    if (dt <= 0) {
      return;
    }
    this.fpsAccumulator += 1 / dt;
    this.fpsFrameCount += 1;
    if (this.fpsFrameCount >= 20) {
      this.averageFps = this.fpsAccumulator / this.fpsFrameCount;
      this.fpsAccumulator = 0;
      this.fpsFrameCount = 0;
    }
  }

  private onKeyDown(event: EventKeyboard) {
    if (event.keyCode === KeyCode.SPACE) {
      this.tryJump();
    }
    if (event.keyCode === KeyCode.ESCAPE) {
      if (this.screen === 'playing') {
        this.pauseGame();
      } else if (this.screen === 'paused') {
        this.resumeGame();
      }
    }
  }

  private bindButton(name: string, handler: () => void) {
    const node = this.requireNode(name);
    node.on(Node.EventType.TOUCH_START, () => node.setScale(0.97, 0.97, 1), this);
    node.on(Node.EventType.TOUCH_CANCEL, () => node.setScale(1, 1, 1), this);
    node.on(Node.EventType.TOUCH_END, () => {
      node.setScale(1, 1, 1);
      handler();
    }, this);
  }

  private hideOverlayPanels() {
    this.requireNode('PausePanel').active = false;
    this.requireNode('SuccessPanel').active = false;
    this.requireNode('FailPanel').active = false;
  }

  private reloadCurrentLevel() {
    localStorage.setItem(SELECTED_LEVEL_KEY, String(this.currentLevelIndex));
    director.loadScene('Game');
  }

  private persistProgress() {
    this.progressStore.save(this.progress);
  }

  private getPlayerRect(): RectItem {
    return {
      x: this.player.x,
      y: this.player.y,
      width: this.player.width - 12,
      height: this.player.height - 8,
    };
  }

  private rectsOverlap(a: RectItem, b: RectItem): boolean {
    return Math.abs(a.x - b.x) * 2 < a.width + b.width && Math.abs(a.y - b.y) * 2 < a.height + b.height;
  }

  private calculateRank(level: LevelData, stars: number, time: number): number {
    let rank = 1;
    if (stars >= Math.ceil(level.stars.length * 0.6)) {
      rank += 1;
    }
    if (stars === level.stars.length || time <= level.recommendedTime) {
      rank += 1;
    }
    return Math.min(3, rank);
  }

  private setLabel(name: string, text: string) {
    const label = this.requireNode(name).getComponent(Label);
    if (label) {
      label.string = text;
    }
  }

  private requireNode(name: string): Node {
    const result = this.findNode(name);
    if (!result) {
      throw new Error(`Missing node: ${name}`);
    }
    return result;
  }

  private findNode(name: string): Node | null {
    if (this.node.name === name) {
      return this.node;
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

  private findNodeIn(root: Node, name: string): Node | null {
    if (root.name === name) {
      return root;
    }
    const queue = [...root.children];
    while (queue.length) {
      const current = queue.shift()!;
      if (current.name === name) {
        return current;
      }
      queue.push(...current.children);
    }
    return null;
  }

  private viewHalfWidth(): number {
    return view.getVisibleSize().width * 0.5;
  }

  private clamp(value: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, value));
  }
}

