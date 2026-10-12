import { Label, Node } from 'cc';

/**
 * UI 控制器（模块拆分）：负责场景节点查找与文本更新。
 * 按钮绑定、弹窗显隐等与玩法强耦合的操作仍由场景控制器负责，
 * 这里只提供"按名字找到节点 / 更新 Label"的基础能力，避免重复遍历。
 */
export class UIController {
  constructor(private readonly root: Node) {}

  findNode(name: string): Node | null {
    if (this.root.name === name) {
      return this.root;
    }
    const queue = [...this.root.children];
    while (queue.length) {
      const current = queue.shift()!;
      if (current.name === name) {
        return current;
      }
      queue.push(...current.children);
    }
    return null;
  }

  requireNode(name: string): Node {
    const node = this.findNode(name);
    if (!node) {
      throw new Error(`Missing node: ${name}`);
    }
    return node;
  }

  setLabel(name: string, text: string) {
    const label = this.requireNode(name).getComponent(Label);
    if (label) {
      label.string = text;
    }
  }
}
