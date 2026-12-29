<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 控件在语义树里的角色：回答"这是什么控件"，供检查器 / 自动化 / 朗读器按角色查找。
 *
 * ★★ **赋值，不是覆写**：角色一律由控件在自己的构造/设值处给 `Widget::semantics()`
 *   赋值（字段），绝不做成虚方法 —— tpc 全程序去虚化会静默忽略"基类默认 + 子类覆写"，
 *   症状是所有节点角色为空且编译期不报错。
 * ★ string backed：`value` 就是序列化形状（直接进 devtools 快照的语义段），不含平台编号，
 *   改 value 不改 ABI。
 * ★ 加角色的判据：人能指着说"这是一个 X"，且属于内容/交互/集合/状态/壳五类之一。
 *   纯布局装饰（`SizedBox`/`Row`/`Card` 等）不给 —— 它们是结构不是语义，会给搜索添噪；
 *   叶子内容（`Text`/`Icon`/`Image`）也不给 —— 没有语义合并，`hitTest()` 取最深节点，
 *   给了会让选中按钮时选到里面的文字，需要可查找时用 `name` 表达。没有声明控件的角色不进这里。
 * ★ 每个 case 都必须在 `cpp-src/win32/uia.cc` 的 `uiaControlTypeFor()` 里有一行 ——
 *   漏了会静默掉到 `Custom`，客户端认不出控件类型（`cppbridge` 判据守着）。
 *
 * @api
 */
enum SemanticsRole: string
{
    /** 可点击的交互控件（`Button` / `NavButton`） */
    case Button = 'button';

    /** 可编辑文本（`TextField` / `TextArea`）—— name 取它的 label 或占位符 */
    case TextField = 'textfield';

    /**
     * 下拉选择（`Select` / `ComboBox` 的触发框）。
     *
     * ★ 组合控件自己占一个节点，内部框不另立节点 —— 与 `TreeView` 把行按钮改成
     *   `TreeItem` 同形。展开态由 State 在 `build()` 里现算（`semanticsState()`），
     *   开合各标脏一次，不需要回写 Widget 或新增 Element 钩子。
     * ★ 换 ControlType 会同时掉出 `InvokePattern` 与 `ValuePattern` 的条件（两者
     *   都按 ControlType 分派）⇒ `uia.cc` 三处必须一起改，否则"鼠标点得开、读屏
     *   点不动"或"读得出、写不进"。
     */
    case ComboBox = 'combobox';

    /** 可滚动视口（`ScrollView` / `LazyColumn`） */
    case Scroll = 'scroll';

    /**
     * 表格（`Table`）—— name 取表名。
     *
     * 一个控件只声明一个角色，所以 `Table` 用本角色而非 `Scroll`：滚轮路由走 `Scrollable`
     * 接口（State 层），与语义树无关，不打架。
     */
    case Table = 'table';

    /**
     * 层级数据树（`TreeView`）—— name 取树名。
     *
     * 可滚动由内部 `LazyColumn`（子节点，角色 `Scroll`）承担，本节点声明 `tree`：
     * 检查器按 `tree` 找树、按 `scroll` 找滚动区，不抢。
     */
    case Tree = 'tree';

    /**
     * 树里的一行（`TreeView`）—— name 取行标签。
     *
     * 不再借用 `Button` 角色：那会被读屏念成"一堆按钮"，层级与展开态全丢。
     * ★ 换角色会掐掉 `InvokePattern`（`drift_win32.cc` 的 `simplePattern()` 按
     *   ControlType 分派）⇒ "鼠标点得动、读屏点不动"，两处条件必须同时改。
     */
    case TreeItem = 'treeitem';

    /**
     * 表格里的一行（`Table`）—— name 取「行 N」（视口内绝对行序，1-based）。
     *
     * 声明者是 `Table` 的行容器，是集合族节点的破例：读屏要逐行问 `IsSelected`，
     * 而 `Table` 只有一个节点，装不下"哪几行被选中"。别用到通用布局盒。
     * ★ 与 `TreeItem` 不同：这里换成 DataItem 不会掐掉 Pattern ——
     *   `SelectionItemPattern` 按 `selectState != 0` 分派（与 ControlType 无关），
     *   `Select()` 走 `invokeSemanticsNode()` 合成点击，不要求 `InvokePattern`。
     * ★ 只在整行可选的表里声明；格级选择不声明（`selected: false` 是 1 ⇒ 会挂上
     *   Pattern = "能选中却点不动"）。
     */
    case Row = 'row';

    /** 模态对话框（`Modal`）—— name 取标题 */
    case Dialog = 'dialog';

    /**
     * 菜单栏（`MenuBar`）—— 无 name（名字在各个菜单标题上）。
     *
     * 与 `Menu` / `MenuItem` 一起补齐：从前整个菜单族都借 `button`，读屏念成
     * "文件，按钮" —— 用户会以为点一下直接执行，而它其实只是展开。
     */
    case MenuBar = 'menubar';

    /**
     * 菜单标题 / 下拉菜单（`Menu`）—— name 取标题。
     *
     * ★ 展开态尚未声明：开合由应用调 `showMenu()` / `closeMenu()` 完成，事实住在
     *   `OverlayManager`，`Menu::build()` 读不到。要像组合框那样给
     *   `semanticsState(expanded:)`，得先开一条只读通道。
     */
    case Menu = 'menu';

    /**
     * 菜单项（`MenuItem`）—— name 取标签。
     *
     * ★ 与 `TreeItem` 同一条陷阱：换控制类型会掐掉 `InvokePattern`（`uia.cc` 按
     *   ControlType 分派）⇒ Invoke 的条件必须同时含 MenuItem，否则"鼠标点得动、
     *   读屏点不动"。
     */
    case MenuItem = 'menuitem';

    /** 菜单里的分隔线（`MenuItem::separator()`）—— 无 name、无 Pattern，只表态 */
    case Separator = 'separator';

    /** 复选框（`Checkbox`）—— value = `checked` / `unchecked` */
    case Checkbox = 'checkbox';

    /** 单选钮（`Radio`）—— value = 选中时的自己的值，未选中为空 */
    case Radio = 'radio';

    /** 开关（`Switch`）—— value = `checked` / `unchecked` */
    case Switch = 'switch';

    /** 进度（`Progress`）—— value = 「37%」这种百分读数 */
    case Progress = 'progress';

    /** 连续取值（`Slider`）—— value = 「42」这种读数（W8-2） */
    case Slider = 'slider';

    /**
     * 是否是**交互角色**（可聚焦 / 可操作，读屏要靠可访问名识别）。
     *
     * ★ 穷尽 `match` 无 default：新增角色必须在这里归一次类（漏了运行期抛
     *   `UnhandledMatchError`，不会静默当成结构角色）。
     *
     * @api
     */
    public function isInteractive(): bool
    {
        return match ($this) {
            self::Button, self::TextField, self::ComboBox, self::Checkbox,
            self::Radio, self::Switch, self::Slider, self::MenuItem, self::TreeItem => true,
            self::Scroll, self::Table, self::Tree, self::Row, self::Dialog,
            self::MenuBar, self::Menu, self::Separator, self::Progress => false,
        };
    }
}
