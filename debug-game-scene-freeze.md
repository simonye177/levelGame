# Debug Session: game-scene-freeze
- **Status**: [OPEN]
- **Issue**: 运行 `Game.scene` 时，角色掉落仍然报错；并且一旦打开过 `Game.scene`，再切换到别的场景时会卡死并报错。
- **Debug Server**: not-started
- **Log File**: .dbg/trae-debug-log-game-scene-freeze.ndjson

## Reproduction Steps
1. 在 Cocos Creator 中打开并运行 `Game.scene`。
2. 进入关卡，角色掉落，观察运行时报错。
3. 停止或切换到其他场景。
4. 观察编辑器卡死或场景切换报错。

## Hypotheses & Verification
| ID | Hypothesis | Likelihood | Effort | Evidence |
|----|------------|------------|--------|----------|
| A | `GameNodeFactory.createGraphicsNode()` 已经把节点挂到父节点，`WorldRenderer` / `BackgroundRenderer` 又重复 `addChild`，导致父子关系或 sibling 数据损坏 | High | Low | Confirmed |
| B | `clearChildren()` 直接 `destroy()` 了由手写场景提供的静态节点，导致场景销毁/切换阶段出现坏引用 | High | Low | Inconclusive |
| C | 掉落失败流程只是触发点，真正的坏状态在 `Game.scene` 初始化构建阶段就已经产生 | High | Low | Confirmed |
| D | `Game.scene` 中仍存在少量序列化结构异常，只有在离开场景或销毁节点树时才触发 | Medium | Medium | Inconclusive |
| E | 某个运行时创建节点缺少引擎期望的组件/父节点状态，进入 sibling 排序或 pre-destroy 时触发异常 | Medium | Medium | Inconclusive |

## Log Evidence
- 用户当前反馈：
  - 掉落时仍出现和之前相同的报错
  - 进入过 `Game.scene` 后，切换到其他场景时卡死并报错
- `project.log` 已出现：
  - `You are trying to destroy a object twice or more`
  - `Cannot read properties of undefined (reading 'indexOf')`
  - 错误位置落在 `Node._onPreDestroyBase`
- 代码证据：
  - `GameNodeFactory.createGraphicsNode()` 已执行 `parent.addChild(node)`
  - `WorldRenderer.build()` 中同一批节点又被再次 `this.worldRoot.addChild(node)`

## Verification Conclusion
- 已实施最小修复：移除 `WorldRenderer.build()` 中对平台、障碍、星星、终点、玩家的重复 `addChild`。
- 当前保留埋点，用于做一次 `post-fix` 验证。
