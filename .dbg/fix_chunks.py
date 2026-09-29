# -*- coding: utf-8 -*-
# 临时修复脚本：把昨天误编译进 chunk 的 getBundle 诊断代码移除，恢复原始 attachGeneratedSprite。
import io

files = [
    r'E:\xuye\levelGame\temp\programming\packer-driver\targets\preview\chunks\34\34e321f9386cbc0fe7dff2c705db87c6c6c40b4f.js',
    r'E:\xuye\levelGame\temp\programming\packer-driver\targets\editor\chunks\34\34e321f9386cbc0fe7dff2c705db87c6c6c40b4f.js',
]

old = '''        attachGeneratedSprite(node, resourcePath) {
          var bundle = resources.getBundle('resources');
          console.log('[ART-LOAD-START]', resourcePath, 'bundle:', bundle ? bundle.name : 'NO-BUNDLE');
          resources.load(resourcePath, SpriteFrame, (error, frame) => {
            var _node$getComponent;

            if (error || !frame || !node.isValid) {
              if (error) console.error('[ART-LOAD-FAIL]', resourcePath, error);
              return;
            }

            console.log('[ART-LOAD-OK]', resourcePath);
'''
new = '''        attachGeneratedSprite(node, resourcePath) {
          resources.load(resourcePath, SpriteFrame, (error, frame) => {
            var _node$getComponent;

            if (error || !frame || !node.isValid) {
              return;
            }

'''
old2 = '''        attachGeneratedSprite(node, resourcePath) {
          const bundle = resources.getBundle('resources');
          console.log('[ART-LOAD-START]', resourcePath, 'bundle:', bundle ? bundle.name : 'NO-BUNDLE');
          resources.load(resourcePath, SpriteFrame, (error, frame) => {
            var _node$getComponent;

            if (error || !frame || !node.isValid) {
              if (error) console.error('[ART-LOAD-FAIL]', resourcePath, error);
              return;
            }

            console.log('[ART-LOAD-OK]', resourcePath);
'''
new2 = '''        attachGeneratedSprite(node, resourcePath) {
          resources.load(resourcePath, SpriteFrame, (error, frame) => {
            var _node$getComponent;

            if (error || !frame || !node.isValid) {
              return;
            }

'''
for f in files:
    with io.open(f, 'r', encoding='utf-8') as fh:
        c = fh.read()
    if old in c:
        c2 = c.replace(old, new)
    elif old2 in c:
        c2 = c.replace(old2, new2)
    else:
        print('OLD BLOCK NOT FOUND in', f)
        continue
    assert 'getBundle' not in c2, 'getBundle still present!'
    assert 'ART-LOAD' not in c2, 'ART-LOAD still present!'
    with io.open(f, 'w', encoding='utf-8', newline='') as fh:
        fh.write(c2)
    print('FIXED', f, 'len', len(c), '->', len(c2))
print('done')
