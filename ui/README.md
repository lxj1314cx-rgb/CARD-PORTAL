# Fabric Kit 组件工程

后台 UI 使用 [Fabric Kit](https://fabrickit.org) 的官方组件（React 19 + Tailwind 4），
通过 shadcn registry 安装真实源码，构建后以「React 岛」挂载到 PHP 页面。

## 目录

```
src/
├── components/fabricui/   registry 安装的组件（sheet / popover / button / input / textarea / badge）
├── lib/fabricui/          组件自带的无框架引擎（cloth-drop / dither / mount 等）
├── lib/api.ts             接口封装（CSRF + FormData + JSON 错误）
├── fabric-sheet.tsx       工单详情面板（业务封装）
├── card-create.tsx        卡密批量签发 Popover（业务封装）
├── card-list-controls.tsx 卡密搜索与翻页（InputGroup + Button）
├── island.css             挂载容器与业务区块样式
├── index.css              Tailwind + Fabric Kit 主题变量
└── main.tsx               挂载入口
```

## 常用命令

```bash
npm install        # 首次安装
npm run dev        # 本地调试（index.html 提供 #fabric-ui-root 容器）
npm run build      # 构建到 ../assets/dist/app.js 与 app.css
```

构建产物已入库，**部署不需要 Node**。

## 新增组件

```bash
npx shadcn@latest add https://fabrickit.org/r/<组件名>.json
```

组件会落到 `src/components/fabricui/`，其依赖引擎落到 `src/lib/fabricui/`。
之后在 `src/` 里引用并 `npm run build`，页面用 `<script type="module">` 加载产物即可。

## 与 PHP 的边界

- PHP 负责渲染页面与接口（`action.php` 等），不关心 React。
- 页面有两个挂载点：`#fabric-ui-root`（Sheet）与 `#fabric-cards-root`（Popover），缺哪个就跳过。
- `assets/js/admin.js` 通过自定义事件与组件通信：
  - `fk:open-ticket` → 打开详情面板；组件回抛 `fk:delivered` → 列表刷新
  - 组件生成卡密后回抛 `fk:cards-created` → 页面展示明文并刷新
  - 搜索/翻页：`fk:cards-filter`、`fk:cards-page` 下行，`fk:cards-pageinfo` 上行
- 组件只操作自己的挂载点内部，不接管整页。
- Tailwind 仅引入 `theme` + `utilities`，跳过 preflight，避免影响 PHP 页面既有样式。
