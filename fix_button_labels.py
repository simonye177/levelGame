# -*- coding: utf-8 -*-
"""重构 PanelSuccess/PanelFail 的按钮：把按钮节点上的 Label 组件拆成 Label 子节点。
新子树追加到数组末尾，避免新旧 id 空间冲突。"""
import json

BTN_NAMES = ('SuccessNextButton', 'SuccessRetryButton', 'SuccessMenuButton',
             'FailRetryButton', 'FailSelectButton')

def build_label_subtree(parent_id, text, root_id, asset_id, tag):
    """返回 6 个对象：LabelNode / UITransform / CompPrefabInfo / Label / CompPrefabInfo / PrefabInfo
    内部 __id__ 用占位（稍后按追加位置修正）"""
    return [
        {"__type__": "cc.Node", "_name": "Label", "_objFlags": 0,
         "_parent": {"__id__": parent_id}, "_children": [], "_active": True,
         "_components": [{"__id__": 0}, {"__id__": 0}], "_prefab": {"__id__": 0},
         "_lpos": {"__type__": "cc.Vec3", "x": 0, "y": 0, "z": 0},
         "_lrot": {"__type__": "cc.Quat", "x": 0, "y": 0, "z": 0, "w": 1},
         "_lscale": {"__type__": "cc.Vec3", "x": 1, "y": 1, "z": 1},
         "_layer": 33554432, "_euler": {"__type__": "cc.Vec3", "x": 0, "y": 0, "z": 0},
         "_id": ""},
        {"__type__": "cc.UITransform", "_name": "", "_objFlags": 0,
         "node": {"__id__": 0}, "_enabled": True, "__prefab": {"__id__": 0},
         "_contentSize": {"__type__": "cc.Size", "width": 88, "height": 30},
         "_anchorPoint": {"__type__": "cc.Vec2", "x": 0.5, "y": 0.5}, "_id": ""},
        {"__type__": "cc.CompPrefabInfo", "fileId": "pf%sLabelUt0000001" % tag},
        {"__type__": "cc.Label", "_name": "", "_objFlags": 0,
         "node": {"__id__": 0}, "_enabled": True, "__prefab": {"__id__": 0},
         "_customMaterial": None, "_srcBlendFactor": 2, "_dstBlendFactor": 4,
         "_color": {"__type__": "cc.Color", "r": 245, "g": 248, "b": 255, "a": 255},
         "_string": text, "_horizontalAlign": 1, "_verticalAlign": 1,
         "_actualFontSize": 18, "_fontSize": 18, "_fontFamily": "Arial", "_lineHeight": 26,
         "_overflow": 0, "_enableWrapText": True, "_font": None, "_isSystemFontUsed": True,
         "_spacingX": 0, "_isItalic": False, "_isBold": False, "_isUnderline": False,
         "_underlineHeight": 2, "_cacheMode": 0, "_enableOutline": False,
         "_outlineColor": {"__type__": "cc.Color", "r": 0, "g": 0, "b": 0, "a": 255},
         "_outlineWidth": 2, "_enableShadow": False,
         "_shadowColor": {"__type__": "cc.Color", "r": 0, "g": 0, "b": 0, "a": 255},
         "_shadowOffset": {"__type__": "cc.Vec2", "x": 2, "y": 2}, "_shadowBlur": 2, "_id": ""},
        {"__type__": "cc.CompPrefabInfo", "fileId": "pf%sLabelLb0000002" % tag},
        {"__type__": "cc.PrefabInfo", "root": {"__id__": root_id}, "asset": {"__id__": asset_id},
         "fileId": "pf%sLabelPfb0000003" % tag},
    ]

def fix(path, tag_by_name):
    with open(path, encoding='utf-8') as f:
        data = json.load(f)

    buttons = {}
    for i, o in enumerate(data):
        if not (isinstance(o, dict) and o.get('__type__') == 'cc.Node'):
            continue
        if o.get('_name') in BTN_NAMES:
            comps = [c['__id__'] for c in o.get('_components', [])]
            lbl = [c for c in comps if isinstance(data[c], dict) and data[c].get('__type__') == 'cc.Label']
            if lbl:
                buttons[i] = (o, comps, lbl[0])

    to_remove = set()
    for bid, (node, comps, lbl_id) in buttons.items():
        to_remove.add(lbl_id)
        after = lbl_id + 1
        if after < len(data) and isinstance(data[after], dict) and data[after].get('__type__') == 'cc.CompPrefabInfo':
            to_remove.add(after)

    # 重建旧数组（跳过被删对象），旧 id 映射
    mapping = {}
    old_only = []
    for i, o in enumerate(data):
        if i in to_remove:
            continue
        mapping[i] = len(old_only)
        old_only.append(o)

    # 新子树追加到末尾
    subtrees = []  # (按钮节点旧id, [新对象], base_id)
    for bid, (node, comps, lbl_id) in buttons.items():
        base = len(old_only) + len(subtrees) * 6
        subtree = build_label_subtree(mapping[bid], data[lbl_id].get('_string', '按钮'),
                                      mapping[1], mapping[0], tag_by_name.get(bid, 'Btn'))
        subtrees.append((bid, subtree, base))

    # 修正新子树内部引用（base 之后无重叠：base >= 旧数组长度）
    for bid, subtree, base in subtrees:
        subtree[0]['_components'][0]['__id__'] = base + 1
        subtree[0]['_components'][1]['__id__'] = base + 3
        subtree[0]['_prefab']['__id__'] = base + 5
        subtree[1]['node']['__id__'] = base
        subtree[1]['__prefab']['__id__'] = base + 2
        subtree[3]['node']['__id__'] = base
        subtree[3]['__prefab']['__id__'] = base + 4

    new_data = list(old_only)
    for bid, subtree, base in subtrees:
        new_data.extend(subtree)

    # 重写旧对象引用
    def rewrite(obj):
        if isinstance(obj, dict):
            if '__id__' in obj and isinstance(obj['__id__'], int):
                old = obj['__id__']
                if old in mapping:
                    obj['__id__'] = mapping[old]
            for v in obj.values():
                rewrite(v)
        elif isinstance(obj, list):
            for v in obj:
                rewrite(v)
    rewrite(old_only)

    # 按钮节点：去掉 Label 组件引用、_children 加 LabelNode
    for bid, subtree, base in subtrees:
        node = old_only[mapping[bid]]
        node['_components'] = [c for c in node['_components'] if c['__id__'] != mapping.get(buttons[bid][2])]
        node['_children'] = node.get('_children', []) + [{"__id__": base}]

    with open(path, 'w', encoding='utf-8') as f:
        json.dump(new_data, f, ensure_ascii=False, indent=2)
    print(path, 'old=', len(data), 'new=', len(new_data))

fix(r'E:\xuye\levelGame\assets\resources\prefabs\PanelSuccess.prefab',
    {25: 'SucNext', 33: 'SucRetry', 41: 'SucMenu'})
fix(r'E:\xuye\levelGame\assets\resources\prefabs\PanelFail.prefab',
    {19: 'FailRetry', 27: 'FailSelect'})
print('done')
