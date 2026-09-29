# 资源替换建议

当前项目已经可以直接运行，但为了更适合毕业设计展示，建议把程序化绘制的角色、平台、UI 和音频替换成统一风格资源。

## 优先推荐

### 1. 平台跳跃主资源

- Kenney
  - 站点：<https://kenney.nl/assets>
  - 推荐关键词：
    - `New Platformer Pack`
    - `Pixel Platformer`
    - `Platformer Characters`
    - `Background Elements`
  - 优点：
    - 风格统一
    - 资源丰富
    - 适合快速整合

- Pixel Frog
  - 站点：<https://pixelfrog-assets.itch.io/>
  - 推荐包：
    - `Pixel Adventure`
    - `Treasure Hunters`
    - `Kings and Pigs`
  - 优点：
    - 动画完整
    - 角色、陷阱、地块、背景都比较齐
    - 很适合横版闯关

- Ansimuz
  - 站点：<https://ansimuz.itch.io/>
  - 推荐方向：
    - 平台关卡背景
    - 像素特效
    - 横版地图装饰

## UI 资源

- Kenney UI Pack
  - <https://kenney.nl/assets>
- Tiny RPG GUI 系列
  - itch.io 搜索 `Tiny RPG GUI`
- 免费像素 UI 集合页
  - <https://itch.io/game-assets/free/tag-hud>

建议替换位置：

- 主菜单按钮
- 选关卡片
- 暂停弹窗
- 结算界面
- 右下角跳跃按钮

## 动画资源

优先找这些内容：

- 角色待机、跑步、起跳、下落、受击
- 星星旋转或闪烁
- 地刺弹出/收回
- 终点旗帜摆动
- 收集粒子

推荐方向：

- Pixel Frog 的角色和陷阱动画
- itch.io 平台跳跃动画资源页
  - <https://itch.io/game-assets/genre-platformer/tag-animation>
- 免费特效资源
  - <https://nyknck.itch.io/fx062>

## 音乐与音效

建议至少准备：

- 1 条主菜单循环 BGM
- 1 条关卡循环 BGM
- 跳跃音效
- 收集星星音效
- 失败音效
- 通关音效
- 按钮点击音效

推荐来源：

- Kenney Audio / Music
  - <https://kenney.nl/assets>
- OpenGameArt
  - <https://opengameart.org/>
- itch.io 免费音乐页
  - <https://itch.io/game-assets/tag-free-music>

## 最稳妥的替换顺序

1. 先替换角色动画
2. 再替换平台和陷阱贴图
3. 再替换背景层
4. 再替换 UI 按钮与弹窗
5. 最后补入 BGM 和音效

## 资源整合建议

- 统一选择一套主风格，不要混太多作者
- 下载资源后先确认是否允许商用和二次分发
- 尽量保留原作者链接，方便论文附录写“资源来源”
- 导入 Cocos 后优先做成：
  - 角色动画 clip
  - 地块图集 atlas
  - UI 图集 atlas
  - 音频 clips

## 你下一步最值得做的升级

如果要把这个项目直接提升到更像“成品展示”的水平，我最推荐：

1. 用 Pixel Frog 替换角色、星星、地刺和关卡装饰
2. 用 Kenney 替换按钮、图标和菜单面板
3. 补 2 条循环音乐和 6 个基础音效

## 本次已加入的可替换资源

项目内的整套 PNG 资源位于 `assets/resources/art`，均为本次重新设计并生成的原创“月光云岛”风格，不使用 SVG，也不依赖第三方版权：

- `player.png`：青绿兜帽、珊瑚披风和金色提灯冒险者
- `platform.png`：带珊瑚下沿的浮云平台
- `hazard.png`：珊瑚与琥珀晶体风刃尖刺
- `star.png`：青金外圈的天空火花收集物
- `goal.png`：月牙旗杆与珊瑚终点旗
- `cloud.png`：带星尘纹理的漂浮云朵
- `menu-bg.png`：月光、浮岛和远山菜单背景
- `game-bg.png`：横版关卡用的开阔云岛夜景背景
- `button-primary.png` / `button-secondary.png`：主按钮与次按钮
- `panel.png` / `panel-success.png` / `panel-fail.png`：暂停、成功、失败弹窗边框
- `level-card.png` / `level-card-locked.png`：选关卡片和锁定卡片
- `jump-button.png`：触摸端圆形跳跃按钮

运行时会优先加载对应 PNG，资源数据库尚未刷新时保留原有 Graphics 绘制作为兜底；PNG 的透明通道和节点自适应不会改变碰撞与关卡数据。
