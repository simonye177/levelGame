import { _decorator, Color, Component, EventKeyboard, Input, KeyCode, Label, Node, ResolutionPolicy, UITransform, Vec3, director, input, view } from 'cc';
import { EDITOR } from 'cc/env';
import { AudioManager } from './scripts/AudioManager';
import { BackgroundRenderer } from './scripts/BackgroundRenderer';
import { createDefaultProgress, buildStressLevel, createPlayerState, loadLevels } from './scripts/GameData';
import { GameManager } from './scripts/GameManager';
import { GameNodeFactory, type PrefabKey } from './scripts/GameNodeFactory';
import { PlayerController } from './scripts/PlayerController';
import { ProgressStore } from './scripts/ProgressStore';
import { UIController } from './scripts/UIController';
import { DESIGN_HEIGHT, DESIGN_WIDTH, SELECTED_LEVEL_KEY, type LevelData, type ProgressData } from './scripts/GameTypes';
import { WorldRenderer, type RenderMode } from './scripts/WorldRenderer';

const { ccclass } = _decorator;

/** 压测 FPS 采样窗口（秒）：进入对局后连续采样，作为论文性能对比数据 */
const PERF_SAMPLE_SECONDS = 10;

/**
 * 游戏场景控制器（模块拆分后的装配层）：
 * - GameManager：对局状态机（倒计时/对局/暂停/成功/失败）与计时、星级规则
 * - PlayerController：角色运动物理与平台碰撞
 * - UIController：场景节点查找与 Label 文本更新
 * - WorldRenderer / BackgroundRenderer：世界与背景渲染（对象池 + 可视剔除）
 * 本类负责组装以上模块、处理输入、驱动渲染循环、更新存档与音效。
 */
@ccclass('GameSceneController')
export class GameSceneController extends Component {
  private readonly progressStore = new ProgressStore();
  private readonly gameManager = new GameManager();
  private readonly playerController = new PlayerController(createPlayerState());

  private levels: LevelData[] = [];
  private factory!: GameNodeFactory;
  private backgroundRenderer!: BackgroundRenderer;
  private worldRenderer!: WorldRenderer;
  private ui!: UIController;
  private audio!: AudioManager;

  private progress: ProgressData = createDefaultProgress();
  private currentLevelIndex = 0;
  private currentLevel!: LevelData;
  private cameraX = 0;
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

  // ---- 论文性能实验：压测关 + 优化前/后双模式 + FPS 采样 ----
  private perfMode: RenderMode = 'optimized';
  private perfEnabled = false;
  private isStressMode = false;
  private perfSampling = false;
  private perfSampleDone = false;
  private perfElapsed = 0;
  private perfFpsSamples: number[] = [];
  private perfBuildMs = 0;
  private perfNodeCount = 0;

  onLoad() {
    if (EDITOR) {
      return;
    }
    this.parsePerfParams();
    // FIXED_HEIGHT：高度恒为设计高度撑满屏幕，宽度随屏幕比例自适应，
    // 配合背景跟随可视尺寸铺满，任何屏幕比例下都不会出现 letterbox 漏底。
    view.setDesignResolutionSize(DESIGN_WIDTH, DESIGN_HEIGHT, ResolutionPolicy.FIXED_HEIGHT);
    this.factory = new GameNodeFactory(this.node);
    this.ui = new UIController(this.node);
    this.backgroundRoot = this.requireNode('BackgroundRoot');
    this.worldRoot = this.requireNode('WorldRoot');
    this.hudRoot = this.requireNode('HudRoot');
    this.touchRoot = this.requireNode('TouchRoot');
    this.overlayRoot = this.requireNode('OverlayRoot');
    void this.initialize();
  }

  /** 读取 URL 参数：stress=1 启用压测关；perf=baseline|optimized 切换渲染模式 */
  private parsePerfParams() {
    try {
      const params = new URLSearchParams(window.location.search);
      this.isStressMode = params.get('stress') === '1';
      const perf = params.get('perf');
      this.perfMode = perf === 'baseline' ? 'baseline' : 'optimized';
      this.perfEnabled = this.isStressMode || perf !== null;
    } catch {
      this.perfMode = 'optimized';
      this.perfEnabled = false;
      this.isStressMode = false;
    }
  }

  /**
   * 关卡配置（JSON）与预制体并行预加载；全部成功后再搭场景；
   * 失败则只显示编辑器预览节点，绝不崩溃。
   */
  private async initialize() {
    try {
      const [levels] = await Promise.all([loadLevels(), this.factory.preload()]);
      // 压测模式：用程序生成的压测关替换全部关卡，不污染 levels.json
      this.levels = this.isStressMode ? [buildStressLevel()] : levels;
      this.ensureRuntimeNodes();

      this.backgroundRenderer = new BackgroundRenderer(this.backgroundRoot, this.factory);
      this.worldRenderer = new WorldRenderer(this.worldRoot, this.factory, this.perfMode);
      this.progress = this.progressStore.load();

      this.audio = this.getComponent(AudioManager) ?? this.addComponent(AudioManager);
      this.audio.init(this.progress.bgmEnabled, this.progress.sfxEnabled);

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
    const countdownFinished = this.gameManager.update(dt);
    this.updateAverageFps(dt);
    this.samplePerf(dt);
    this.backgroundRenderer.resizeToView();
    this.backgroundRenderer.updateClouds(dt);
    this.worldRenderer.updateParticles(dt, this.cameraX);

    if (countdownFinished) {
      this.requireNode('CountdownLabel').active = false;
    } else if (this.gameManager.screen === 'countdown') {
      this.updateCountdown();
    } else if (this.gameManager.screen === 'playing') {
      this.updateGameplay(dt);
    }

    this.updateHud();
    this.renderWorld();
  }

  /** 压测 FPS 采样：从关卡搭建完成起采样 PERF_SAMPLE_SECONDS 秒，结束输出对比数据 */
  private samplePerf(dt: number) {
    if (!this.perfEnabled || !this.perfSampling || this.perfSampleDone) {
      return;
    }
    this.perfElapsed += dt;
    if (dt > 0) {
      this.perfFpsSamples.push(1 / dt);
    }
    if (this.perfElapsed < PERF_SAMPLE_SECONDS) {
      // 实时刷新屏幕数据
      const currentAvg = this.perfFpsSamples.length > 0
        ? this.perfFpsSamples.reduce((sum, v) => sum + v, 0) / this.perfFpsSamples.length
        : 0;
      this.setLabel('PerfLabel',
        `压测模式：${this.perfMode === 'baseline' ? '优化前(baseline)' : '优化后(optimized)'}` +
        ` | 搭建 ${this.perfBuildMs.toFixed(1)} ms | 节点 ${this.perfNodeCount}` +
        `\n采样 ${this.perfElapsed.toFixed(1)} / ${PERF_SAMPLE_SECONDS} s | 当前平均 ${currentAvg.toFixed(1)} FPS`);
      return;
    }

    // 采样窗口结束：汇总输出（论文数据采集点）
    this.perfSampleDone = true;
    this.perfSampling = false;
    const samples = this.perfFpsSamples;
    const avg = samples.reduce((sum, v) => sum + v, 0) / samples.length;
    const min = Math.min(...samples);
    const sorted = [...samples].sort((a, b) => a - b);
    const p95 = sorted[Math.floor(sorted.length * 0.05)];
    const renderPerf = this.worldRenderer.getRenderPerf();
    const summary = `[PERF-RESULT] mode=${this.perfMode} build=${this.perfBuildMs.toFixed(1)}ms nodes=${this.perfNodeCount} avgFps=${avg.toFixed(1)} minFps=${min.toFixed(1)} p95Fps=${p95.toFixed(1)} avgRenderMs=${renderPerf.avgMs.toFixed(3)} frames=${samples.length}`;
    console.log(summary);
    this.setLabel('PerfLabel',
      `压测 ${this.perfMode === 'baseline' ? '优化前(baseline)' : '优化后(optimized)'}：` +
      `搭建 ${this.perfBuildMs.toFixed(1)} ms | 节点 ${this.perfNodeCount}` +
      `\n平均 ${avg.toFixed(1)} FPS | 最低 ${min.toFixed(1)} FPS | P95 ${p95.toFixed(1)} FPS`);
  }

  private setupLevel() {
    const selectedIndex = Number(localStorage.getItem(SELECTED_LEVEL_KEY) || Math.max(0, this.progress.unlockedLevel - 1));
    this.currentLevelIndex = this.clamp(selectedIndex, 0, this.levels.length - 1);
    this.currentLevel = this.levels[this.currentLevelIndex];
    this.playerController.state = createPlayerState();
    this.playerController.state.x = this.currentLevel.startX;
    this.playerController.state.y = this.currentLevel.startY;
    this.gameManager.reset();
    this.cameraX = 0;
    this.collectedStars = 0;
    this.totalStars = this.currentLevel.stars.length;

    // 压测：记录关卡搭建耗时（背景 + 世界全部节点）
    const buildStart = performance.now();
    this.backgroundRenderer.buildBackground(this.currentLevel.palette);
    if (this.perfEnabled) {
      // 压测专用：先预热构建一次填充对象池（不计时），再重建一次——
      // 第二次的耗时即"切关"成本：optimized 复用对象池 vs baseline destroy+全新建
      this.worldRenderer.build(this.currentLevel);
      this.worldRenderer.build(this.currentLevel);
    } else {
      this.worldRenderer.build(this.currentLevel);
    }
    this.perfBuildMs = performance.now() - buildStart;
    this.perfNodeCount =
      this.currentLevel.platforms.length +
      this.currentLevel.movingPlatforms.length +
      this.currentLevel.hazards.length +
      this.currentLevel.movingHazards.length +
      this.currentLevel.stars.length;
    if (this.perfEnabled) {
      this.perfSampling = true;
      this.perfSampleDone = false;
      this.perfElapsed = 0;
      this.perfFpsSamples = [];
      this.setLabel('PerfLabel', `压测模式：${this.perfMode === 'baseline' ? '优化前(baseline)' : '优化后(optimized)'} | 关卡搭建 ${this.perfBuildMs.toFixed(1)} ms | 实体节点 ${this.perfNodeCount}`);
    }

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

    // 压测信息显示（默认隐藏，perf/stress 参数开启后显示）
    this.ensureTextNode(this.overlayRoot, 'PerfLabel', '', 16, new Vec3(0, -250, 0), [255, 255, 255], true);
    this.requireNode('PerfLabel').active = this.perfEnabled;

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

  private updateCountdown() {
    const countdownLabel = this.requireNode('CountdownLabel');
    countdownLabel.active = true;
    const display = Math.ceil(this.gameManager.countdown);
    this.setLabel('CountdownLabel', display > 0 ? `${display}` : 'GO');
    const pulse = 1 + Math.max(0, 1 - (this.gameManager.countdown % 1)) * 0.16;
    countdownLabel.setScale(pulse, pulse, 1);
  }

  private updateGameplay(dt: number) {
    this.worldRenderer.updateMovingObjects(this.gameManager.levelTimer + Math.max(0, 3 - this.gameManager.countdown));
    this.playerController.update(dt, this.currentLevel, this.worldRenderer.getPlatformViews(), this.worldRenderer.getMovingPlatformViews(), this.worldRenderer.getPlayerNode());
    if (this.playerController.state.y < -120) {
      this.finishLevel(false);
      return;
    }
    this.checkCollectibles();
    this.checkHazards();
    this.checkGoal();
  }

  private tryJump() {
    if (this.gameManager.screen !== 'playing') {
      return;
    }
    if (!this.playerController.tryJump()) {
      return;
    }
    const player = this.playerController.state;
    this.audio?.playJump();
    this.worldRenderer.spawnBurst(player.x, player.y - 28, this.factory.rgb(this.currentLevel.palette.accent), 8, this.cameraX, this.viewHalfWidth());
  }

  private checkCollectibles() {
    const player = this.playerController.state;
    this.worldRenderer.getStarViews().forEach((star) => {
      if (star.data.collected) {
        return;
      }
      const dx = player.x - star.data.x;
      const dy = player.y - star.data.y;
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
    const playerBox = this.playerController.getRect();
    for (const hazard of this.worldRenderer.getHazardViews()) {
      if (PlayerController.rectsOverlap(playerBox, hazard.data)) {
        this.finishLevel(false);
        return;
      }
    }
    for (const hazard of this.worldRenderer.getMovingHazardViews()) {
      if (PlayerController.rectsOverlap(playerBox, {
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
    const player = this.playerController.state;
    const dx = Math.abs(player.x - this.currentLevel.goalX);
    const dy = Math.abs(player.y - this.currentLevel.goalY);
    if (dx < 44 && dy < 80) {
      this.finishLevel(true);
    }
  }

  private pauseGame() {
    if (!this.gameManager.pause()) {
      return;
    }
    this.requireNode('PausePanel').active = true;
    this.setLabel('PauseStatsLabel', `当前时间 ${this.gameManager.levelTimer.toFixed(1)} s\n平均帧率 ${this.averageFps.toFixed(1)} FPS`);
  }

  private resumeGame() {
    if (!this.gameManager.resume()) {
      return;
    }
    this.requireNode('PausePanel').active = false;
  }

  private finishLevel(success: boolean) {
    if (!this.gameManager.finish(success)) {
      return;
    }

    if (success) {
      const starCount = this.gameManager.calculateRank(this.currentLevel, this.collectedStars, this.gameManager.levelTimer);
      this.progress.bestStars[this.currentLevelIndex] = Math.max(this.progress.bestStars[this.currentLevelIndex] || 0, starCount);
      const bestTime = this.progress.bestTimes[this.currentLevelIndex] || 0;
      if (bestTime <= 0 || this.gameManager.levelTimer < bestTime) {
        this.progress.bestTimes[this.currentLevelIndex] = Number(this.gameManager.levelTimer.toFixed(1));
      }
      this.progress.unlockedLevel = Math.min(6, Math.max(this.progress.unlockedLevel, this.currentLevelIndex + 2));
      this.persistProgress();

      this.hideOverlayPanels();
      this.requireNode('SuccessPanel').active = true;
      this.setLabel('SuccessStarsLabel', `${'★'.repeat(starCount)}${'☆'.repeat(3 - starCount)}`);
      this.setLabel('SuccessStatsLabel', `用时 ${this.gameManager.levelTimer.toFixed(1)} s\n收集 ${this.collectedStars} / ${this.totalStars}\n最佳 ${this.progress.bestTimes[this.currentLevelIndex].toFixed(1)} s`);
      return;
    }

    this.hideOverlayPanels();
    this.requireNode('FailPanel').active = true;
    this.setLabel('FailStatsLabel', `本次收集 ${this.collectedStars} / ${this.totalStars}\n坚持到 ${this.gameManager.levelTimer.toFixed(1)} s`);
  }

  private renderWorld() {
    const screen = this.gameManager.screen;
    if (screen === 'success' || screen === 'fail' || screen === 'paused' || screen === 'playing' || screen === 'countdown') {
      const visibleSize = view.getVisibleSize();
      this.cameraX = this.clamp(this.playerController.state.x - 260, 0, Math.max(0, this.currentLevel.width - visibleSize.width));
      this.worldRenderer.render(this.currentLevel, this.playerController.state, this.cameraX, this.gameManager.levelTimer, this.gameManager.screenTime, visibleSize.width * 0.5);
    }
  }

  private updateHud() {
    this.setLabel('InfoLabel', `第 ${this.currentLevel.id} 关  ${this.currentLevel.name}\n时间 ${this.gameManager.levelTimer.toFixed(1)} s  星星 ${this.collectedStars}/${this.totalStars}`);
    if (this.gameManager.screen === 'playing' || this.gameManager.screen === 'countdown') {
      this.setLabel('TipLabel', this.currentLevel.hint);
    } else if (this.gameManager.screen === 'paused') {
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
      if (this.gameManager.screen === 'playing') {
        this.pauseGame();
      } else if (this.gameManager.screen === 'paused') {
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
      this.audio?.playClick();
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

  private setLabel(name: string, text: string) {
    this.ui.setLabel(name, text);
  }

  private requireNode(name: string): Node {
    return this.ui.requireNode(name);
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
