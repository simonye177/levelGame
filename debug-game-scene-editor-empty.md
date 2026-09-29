# Debug Session: game-scene-editor-empty
- **Status**: [OPEN]
- **Issue**: 当前在 Cocos 编辑器中选择 `Game.scene` 时看不到场景内容，用户希望先只解决编辑器可见性问题，不处理运行时报错。
- **Debug Server**: not-started
- **Log File**: .dbg/trae-debug-log-game-scene-editor-empty.ndjson

## Reproduction Steps
1. 在 Cocos Creator 中打开项目。
2. 在资源面板选择 `assets/Game.scene`。
3. 观察层级或视图中看不到期望的场景内容。

## Hypotheses & Verification
| ID | Hypothesis | Likelihood | Effort | Evidence |
|----|------------|------------|--------|----------|
| A | `Game.scene` 文件里虽然有节点，但这些可见节点不在编辑器当前可见层级或没有正确挂在 Canvas 下 | Medium | Low | Pending |
| B | 打开 `Game.scene` 时，控制器脚本执行了 `clearChildren()`，把本来用于编辑器预览的节点清空了 | High | Low | Pending |
| C | `Game.scene` 中可见节点已经被前面的修改删掉或覆盖，文件本身现在只剩逻辑根节点 | High | Low | Pending |
| D | 场景内容还在，但节点位置/缩放/激活状态异常，导致编辑器里看起来像空白 | Medium | Low | Pending |

## Log Evidence
- 用户反馈：当前优先问题是 `Game.scene` 在编辑器里看不到内容。

## Verification Conclusion
- 待补充
