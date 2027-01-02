<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Errors;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Matrix2D;
use Drift\Geometry\Rect;
use Drift\Text\Paragraph;

/**
 * 绘制命令缓冲：`RecordingCanvas` 把 op 录进这里，`replay()` 回放到任意画布。
 *
 * 生产主树由 `Frame` 直接画，不经过这里；录制用于 `LayerCache` 重绘边界、
 * 测试夹具、预览与 golden。
 *
 * ★ 缓冲复用：命令写在已有槽位上，`reset()` 只归零长度、不重建数组，否则
 *   "先记录再画"会比直接画更慢。
 *
 * @api
 */
final class DisplayList
{
    public const int OP_SAVE = 1;
    public const int OP_RESTORE = 2;
    public const int OP_TRANSLATE = 3;
    public const int OP_PUSH_CLIP = 4;
    public const int OP_POP_CLIP = 5;
    public const int OP_DRAW_RECT = 6;
    /** 段落绘制：`[paragraph, paint, x, y]` —— 位图在回放时才产生 */
    public const int OP_DRAW_PARAGRAPH = 7;
    public const int OP_DRAW_ELLIPSE = 8;   // [rect, paint]
    public const int OP_DRAW_LINE = 9;     // [x1, y1, x2, y2, paint]
    public const int OP_DRAW_PATH = 10;    // [path, paint]
    public const int OP_DRAW_IMAGE = 11;   // [image, ?src, dst]
    public const int OP_DRAW_SHADOW = 12;  // [shadow]
    public const int OP_LAYER_PUSH = 13;   // [opacity]
    public const int OP_LAYER_POP = 14;    // []
    public const int OP_PUSH_CLIP_PATH = 15; // [path]
    public const int OP_BLUR_BACKDROP = 16;  // [sigma, rect]
    /**
     * 仿射变换：`[matrix]` 走引用槽，不拆成 6 个 float。
     *
     * ★ 不拆的理由：`SLOTS = 6` 只有 5 个操作数槽，6 个数放不下；扩槽会让所有
     *   命令每条多两个槽。矩阵与 `Rect` / `Path` / `Paint` 同类的"对象进槽"，
     *   且 `Matrix2D` 不可变，重放期不会被改。纯平移仍录 `OP_TRANSLATE`。
     */
    public const int OP_TRANSFORM = 17;    // [matrix]
    /**
     * 嵌套一张完整的 DisplayList：`[childList]`。
     *
     * ★ 重绘边界命中时，把子边界的整张命令流作为**引用**嵌进父流，而不是逐条
     *   拷贝命令 —— 嵌套边界（ScrollView 套 Table）否则会把每层重录放大成 O(N) 拷贝。
     * ★ 安全前提：layer 的 DisplayList 录完即不可变（`LayerCache::beginRecord()` 每次
     *   new 一张，`reset()` 只给一次性夹具用），且 P0 的上溯失效保证子一变父就作废，
     *   不会有父持着陈旧子引用的窗口。
     */
    public const int OP_DRAW_LIST = 18;   // [childList]
    /**
     * 引用一个保留层：`[layer]`。层对象身份稳定，属性可变 ⇒ 改透明度 / 平移 / 裁剪
     * 不重录命令流，回放时读当前值。
     */
    public const int OP_DRAW_LAYER = 19;  // [layer]
    /** 矩形并集裁剪：`[DamageRegion]`（与当前裁剪求交，与 `OP_PUSH_CLIP` 共用弹栈） */
    public const int OP_PUSH_CLIP_REGION = 20;  // [region]

    /**
     * 每条命令占的槽位数：`[op, a, b, c, d, ref]`。
     *
     * ★ 统一 6 槽是因为 `OP_DRAW_LINE` 要 5 个操作数；不为一种 op 特例化，
     *   record/replay 的寻址才能保持「一条命令一段连续槽位」。
     */
    private const int SLOTS = 6;

    /** 内容身份（每 new 一张换号）：光栅缓存的键靠它判"内容变没变"。 */
    private static int $nextId = 1;

    /** 回放嵌套深度（`OP_DRAW_LIST` 经画布 `drawPicture()` 重入 replay，只能静态计数） */
    private static int $replayDepth = 0;

    private readonly int $id;

    /** @var array<int, mixed> 扁平命令缓冲 —— 复用，不每帧重建 */
    private array $buffer = [];
    private int $length = 0;
    private int $saveDepth = 0;
    private int $clipDepth = 0;

    /** 层深：不配对的 pushLayer 会让后续绘制整体变透而无人知晓。 */
    private int $layerDepth = 0;

    /** 保守外接框的记忆位（录完不变 ⇒ 只算一次）；`null` = 空流或定不了界 */
    private ?Rect $boundsCache = null;

    private bool $boundsReady = false;

    /** 自足判定的记忆位：`null` = 还没算过 */
    private ?bool $selfContained = null;

    public function __construct()
    {
        $this->id = self::$nextId++;
    }

    /**
     * 内容身份（进程内单调递增）。命令流录完即不可变 ⇒ 同一个号就是同一份内容。
     *
     * @api
     */
    public function id(): int
    {
        return $this->id;
    }

    /**
     * 复用缓冲：只归零长度，槽位保留。
     */
    public function reset(): void
    {
        $this->length = 0;
        $this->saveDepth = 0;
        $this->clipDepth = 0;
        $this->layerDepth = 0;
        $this->boundsReady = false;
        $this->boundsCache = null;
        $this->selfContained = null;
    }

    /**
     * 录制一条命令。
     *
     * @param mixed $a
     * @param mixed $b
     * @param mixed $c
     * @param mixed $d
     * @param mixed $ref
     */
    public function record(int $op, $a = null, $b = null, $c = null, $d = null, $ref = null): void
    {
        // OP_* 必须连续（1..OP_PUSH_CLIP_REGION）；新增时追加常量并同步 replay() 分支，
        // 判据见 DisplayListOpCoverageTest。未知 op 会让 replay() 静默丢像素。
        if ($op < self::OP_SAVE || $op > self::OP_PUSH_CLIP_REGION) {
            Errors::report(sprintf(
                'DisplayList::record() 收到未知 op %d —— 新增 OP_* 后必须同步 record() 白名单与 replay() 分支',
                $op,
            ));
        }

        $base = $this->length * self::SLOTS;
        $this->buffer[$base] = $op;
        $this->buffer[$base + 1] = $a;
        $this->buffer[$base + 2] = $b;
        $this->buffer[$base + 3] = $c;
        $this->buffer[$base + 4] = $d;
        $this->buffer[$base + 5] = $ref;
        $this->length++;
        $this->boundsReady = false;
        $this->selfContained = null;

        if ($op === self::OP_SAVE) {
            $this->saveDepth++;
        } elseif ($op === self::OP_RESTORE) {
            $this->saveDepth--;
        } elseif ($op === self::OP_PUSH_CLIP || $op === self::OP_PUSH_CLIP_PATH
            || $op === self::OP_PUSH_CLIP_REGION
        ) {
            // 三种压裁剪共用一条裁剪栈，弹栈都用 popClip() ⇒ 同口径计深，
            // 否则漏 popClip 时 assertBalanced() 抓不到，后续全被裁而无人知晓。
            $this->clipDepth++;
        } elseif ($op === self::OP_POP_CLIP) {
            $this->clipDepth--;
        } elseif ($op === self::OP_LAYER_PUSH) {
            $this->layerDepth++;
        } elseif ($op === self::OP_LAYER_POP) {
            $this->layerDepth--;
        }
    }

    public function count(): int
    {
        return $this->length;
    }

    public function saveDepth(): int
    {
        return $this->saveDepth;
    }

    public function clipDepth(): int
    {
        return $this->clipDepth;
    }

    public function opAt(int $index): int
    {
        return (int) $this->buffer[$index * self::SLOTS];
    }

    /** @return mixed 第 $slot 个操作数（0 起，0 是 opcode 之后的第一项） */
    public function argAt(int $index, int $slot)
    {
        return $this->buffer[$index * self::SLOTS + 1 + $slot];
    }

    /** 估算占用（供性能预算与 devtools） */
    public function estimatedBytes(): int
    {
        return $this->length * self::SLOTS * 16;
    }

    /** 把另一张命令流逐条抄进本流（嵌套引用原样保留）；测试录制面展平用 */
    public function appendFrom(self $other): void
    {
        for ($i = 0, $n = $other->count(); $i < $n; $i++) {
            $this->record(
                $other->opAt($i),
                $other->argAt($i, 0),
                $other->argAt($i, 1),
                $other->argAt($i, 2),
                $other->argAt($i, 3),
                $other->argAt($i, 4),
            );
        }
    }

    /**
     * 保守外接框（局部坐标）：所有绘制 op 的并集，描边 / 阴影 / 文本墨迹按外扩计。
     *
     * 空流 ⇒ `null`；含定不了界的引用层（`OP_DRAW_LAYER` 且层边界未知）⇒ `null`。
     * 裁剪不参与求交（只增不减）—— 拿它当光栅位图的范围，宁可大也不能裁掉墨。
     * 结果记忆化（录完即不可变；`record()` / `reset()` 清记忆）。
     *
     * @api
     */
    public function bounds(): ?Rect
    {
        if ($this->boundsReady) {
            return $this->boundsCache;
        }
        $bounds = $this->computeBounds();
        $this->boundsCache = $bounds;
        $this->boundsReady = true;

        return $bounds;
    }

    /**
     * 背景模糊（`OP_BLUR_BACKDROP`）在根坐标系里的采样/输出矩形列表。
     *
     * 仅用于损伤判定：`null` = 存在**含背景模糊但无法静态展开**的层（自定义层等）
     * ⇒ 调用方退回整帧；空数组 = 没有背景模糊。
     * 不含模糊的 `OP_DRAW_LAYER`（合成位移 / 裁剪 / 不透明度 / 页面转场）直接跳过；
     * 含模糊的内置层（画面 / 裁剪 / 不透明度 / 分组 / 变换）按各自坐标语义展开。
     * 返回的是保守外接框（含 `3*sigma` 模糊采样光晕、不做裁剪交集），
     * 比真实采样区域大不会漏画；sigma 是设备像素口径，按 3σ+1px 外扩。
     *
     * @return list<Rect>|null
     */
    public function backdropRects(): ?array
    {
        if (!$this->containsOp(self::OP_BLUR_BACKDROP)) {
            return [];
        }
        $out = [];
        $a = 1.0;
        $b = 0.0;
        $c = 0.0;
        $d = 1.0;
        $e = 0.0;
        $f = 0.0;
        /** @var list<array{float, float, float, float, float, float}> $stack */
        $stack = [];
        for ($i = 0, $n = $this->length; $i < $n; $i++) {
            $base = $i * self::SLOTS;
            $op = (int) $this->buffer[$base];
            if ($op === self::OP_SAVE) {
                $stack[] = [$a, $b, $c, $d, $e, $f];
            } elseif ($op === self::OP_RESTORE) {
                $saved = \array_pop($stack);
                if ($saved !== null) {
                    $a = (float) $saved[0];
                    $b = (float) $saved[1];
                    $c = (float) $saved[2];
                    $d = (float) $saved[3];
                    $e = (float) $saved[4];
                    $f = (float) $saved[5];
                }
            } elseif ($op === self::OP_TRANSLATE) {
                $dx = (float) $this->buffer[$base + 1];
                $dy = (float) $this->buffer[$base + 2];
                $e += $a * $dx + $c * $dy;
                $f += $b * $dx + $d * $dy;
            } elseif ($op === self::OP_TRANSFORM) {
                $m = $this->buffer[$base + 1];
                if ($m instanceof Matrix2D) {
                    $ma = (float) $m->a;
                    $mb = (float) $m->b;
                    $mc = (float) $m->c;
                    $md = (float) $m->d;
                    $mtx = (float) $m->tx;
                    $mty = (float) $m->ty;
                    $na = $a * $ma + $c * $mb;
                    $nb = $b * $ma + $d * $mb;
                    $nc = $a * $mc + $c * $md;
                    $nd = $b * $mc + $d * $md;
                    $ne = $a * $mtx + $c * $mty + $e;
                    $nf = $b * $mtx + $d * $mty + $f;
                    $a = $na;
                    $b = $nb;
                    $c = $nc;
                    $d = $nd;
                    $e = $ne;
                    $f = $nf;
                }
            } elseif ($op === self::OP_BLUR_BACKDROP) {
                $rect = $this->buffer[$base + 2];
                if ($rect instanceof Rect) {
                    $bounds = self::unionBounds(null, $a, $b, $c, $d, $e, $f, $rect);
                    $out[] = self::padBackdrop($bounds, (float) $this->buffer[$base + 1]);
                }
            } elseif ($op === self::OP_DRAW_LIST) {
                $child = $this->buffer[$base + 1];
                if ($child instanceof self && $child->containsOp(self::OP_BLUR_BACKDROP)) {
                    $inner = $child->backdropRects();
                    if ($inner === null) {
                        return null;
                    }
                    foreach ($inner as $r) {
                        $out[] = self::unionBounds(null, $a, $b, $c, $d, $e, $f, $r);
                    }
                }
            } elseif ($op === self::OP_DRAW_LAYER) {
                $layer = $this->buffer[$base + 1];
                if (!$layer instanceof Layer) {
                    return null;
                }
                // 与背景模糊无关的活层（合成位移 / 裁剪 / 不透明度）不参与定界 ——
                // 否则页面上任意一个动画/裁剪兄弟都会把带模糊的局部帧拖回整帧。
                if (!$layer->containsOp(self::OP_BLUR_BACKDROP)) {
                    continue;
                }
                $inner = self::layerBackdropRects($layer);
                if ($inner === null) {
                    return null;
                }
                foreach ($inner as $r) {
                    $out[] = self::unionBounds(null, $a, $b, $c, $d, $e, $f, $r);
                }
            }
        }

        return $out;
    }

    /**
     * 图层里背景模糊矩形（父坐标系）；`null` = 层含模糊但无法静态展开（自定义层等）。
     *
     * ★ 内置层按 replay 的坐标语义展开：裁剪 / 不透明度 / 裁剪路径不改坐标（不做
     *   裁剪求交，保守取外接），分组拼接子层，变换层按 `offset → matrix → dx/dy`
     *   折算（与 `TransformLayer::bounds()` 同序），画面层递归 `backdropRects()`。
     *
     * @return list<Rect>|null
     */
    private static function layerBackdropRects(Layer $layer, int $depth = 0): ?array
    {
        if ($depth > 32) {
            return null;
        }
        if ($layer instanceof PictureLayer) {
            return $layer->picture->backdropRects();
        }
        if ($layer instanceof ClipRectLayer || $layer instanceof OpacityLayer || $layer instanceof ClipPathLayer) {
            return self::layerBackdropRects($layer->child, $depth + 1);
        }
        if ($layer instanceof GroupLayer) {
            $out = [];
            foreach ($layer->children as $child) {
                $inner = self::layerBackdropRects($child, $depth + 1);
                if ($inner === null) {
                    return null;
                }
                foreach ($inner as $r) {
                    $out[] = $r;
                }
            }

            return $out;
        }
        if ($layer instanceof TransformLayer) {
            $inner = self::layerBackdropRects($layer->child, $depth + 1);
            if ($inner === null) {
                return null;
            }
            $out = [];
            foreach ($inner as $r) {
                $t = $r;
                if ($layer->offsetX !== 0.0 || $layer->offsetY !== 0.0) {
                    $t = $t->translate($layer->offsetX, $layer->offsetY);
                }
                if ($layer->matrix !== null) {
                    $t = $layer->matrix->applyRect($t);
                }
                if ($layer->dx !== 0.0 || $layer->dy !== 0.0) {
                    $t = $t->translate($layer->dx, $layer->dy);
                }
                $out[] = $t;
            }

            return $out;
        }

        return null;
    }

    /**
     * 背景模糊输出矩形外扩采样光晕（Skia `SkImageFilters::Blur` 的有限支撑约 3σ）。
     * 损伤碰到模糊矩形时，光晕内的底色像素也会流进模糊输出 ⇒ 必须一同重放。
     */
    private static function padBackdrop(Rect $rect, float $sigma): Rect
    {
        $pad = \max(0.0, 3.0 * $sigma) + 1.0;

        return Rect::fromLtrb(
            $rect->left - $pad,
            $rect->top - $pad,
            $rect->right() + $pad,
            $rect->bottom() + $pad,
        );
    }

    /**
     * 是否自足：不含活层引用（`OP_DRAW_LAYER`，层属性会变）与背景采样
     * （`OP_BLUR_BACKDROP`，读画布已有像素）。只有自足的流才能按内容身份光栅缓存。
     *
     * @api
     */
    public function isSelfContained(): bool
    {
        if ($this->selfContained !== null) {
            return $this->selfContained;
        }
        $ok = !$this->containsOp(self::OP_DRAW_LAYER) && !$this->containsOp(self::OP_BLUR_BACKDROP);
        $this->selfContained = $ok;

        return $ok;
    }

    private function computeBounds(): ?Rect
    {
        $acc = null;
        // 当前仿射 [a,b,c,d,e,f]：x' = a·x + c·y + e、y' = b·x + d·y + f
        $a = 1.0;
        $b = 0.0;
        $c = 0.0;
        $d = 1.0;
        $e = 0.0;
        $f = 0.0;
        /** @var list<array{float, float, float, float, float, float}> $stack */
        $stack = [];

        for ($i = 0, $n = $this->length; $i < $n; $i++) {
            $base = $i * self::SLOTS;
            $op = (int) $this->buffer[$base];
            if ($op === self::OP_SAVE) {
                $stack[] = [$a, $b, $c, $d, $e, $f];
            } elseif ($op === self::OP_RESTORE) {
                $saved = array_pop($stack);
                if ($saved !== null) {
                    $a = (float) $saved[0];
                    $b = (float) $saved[1];
                    $c = (float) $saved[2];
                    $d = (float) $saved[3];
                    $e = (float) $saved[4];
                    $f = (float) $saved[5];
                }
            } elseif ($op === self::OP_TRANSLATE) {
                $dx = (float) $this->buffer[$base + 1];
                $dy = (float) $this->buffer[$base + 2];
                $e += $a * $dx + $c * $dy;
                $f += $b * $dx + $d * $dy;
            } elseif ($op === self::OP_TRANSFORM) {
                $m = $this->buffer[$base + 1];
                if ($m instanceof Matrix2D) {
                    $ma = (float) $m->a;
                    $mb = (float) $m->b;
                    $mc = (float) $m->c;
                    $md = (float) $m->d;
                    $mtx = (float) $m->tx;
                    $mty = (float) $m->ty;
                    $na = $a * $ma + $c * $mb;
                    $nb = $b * $ma + $d * $mb;
                    $nc = $a * $mc + $c * $md;
                    $nd = $b * $mc + $d * $md;
                    $ne = $a * $mtx + $c * $mty + $e;
                    $nf = $b * $mtx + $d * $mty + $f;
                    $a = $na;
                    $b = $nb;
                    $c = $nc;
                    $d = $nd;
                    $e = $ne;
                    $f = $nf;
                }
            } elseif ($op === self::OP_DRAW_RECT || $op === self::OP_DRAW_ELLIPSE) {
                $rect = $this->buffer[$base + 1];
                $paint = $this->buffer[$base + 2];
                if ($rect instanceof Rect) {
                    $local = $rect;
                    if ($paint instanceof Paint && $paint->isStroke()) {
                        $half = $paint->strokeWidth / 2.0;
                        $local = Rect::fromLtrb(
                            $local->left - $half,
                            $local->top - $half,
                            $local->right() + $half,
                            $local->bottom() + $half,
                        );
                    }
                    $acc = self::unionBounds($acc, $a, $b, $c, $d, $e, $f, $local);
                }
            } elseif ($op === self::OP_DRAW_LINE) {
                $x1 = (float) $this->buffer[$base + 1];
                $y1 = (float) $this->buffer[$base + 2];
                $x2 = (float) $this->buffer[$base + 3];
                $y2 = (float) $this->buffer[$base + 4];
                $paint = $this->buffer[$base + 5];
                $half = $paint instanceof Paint ? $paint->strokeWidth / 2.0 : 0.0;
                $local = Rect::fromLtrb(
                    \min($x1, $x2) - $half,
                    \min($y1, $y2) - $half,
                    \max($x1, $x2) + $half,
                    \max($y1, $y2) + $half,
                );
                $acc = self::unionBounds($acc, $a, $b, $c, $d, $e, $f, $local);
            } elseif ($op === self::OP_DRAW_PATH) {
                $path = $this->buffer[$base + 1];
                $paint = $this->buffer[$base + 2];
                if ($path instanceof Path) {
                    $local = self::pathBounds($path);
                    if ($local !== null) {
                        if ($paint instanceof Paint && $paint->isStroke()) {
                            $half = $paint->strokeWidth / 2.0;
                            $local = Rect::fromLtrb(
                                $local->left - $half,
                                $local->top - $half,
                                $local->right() + $half,
                                $local->bottom() + $half,
                            );
                        }
                        $acc = self::unionBounds($acc, $a, $b, $c, $d, $e, $f, $local);
                    }
                }
            } elseif ($op === self::OP_DRAW_IMAGE) {
                $dst = $this->buffer[$base + 3];
                if ($dst instanceof Rect) {
                    $acc = self::unionBounds($acc, $a, $b, $c, $d, $e, $f, $dst);
                }
            } elseif ($op === self::OP_DRAW_SHADOW) {
                $shadow = $this->buffer[$base + 1];
                if ($shadow instanceof Shadow) {
                    $rect = $shadow->rect;
                    $grow = 3.0 * $shadow->blur + 1.0;
                    $local = Rect::fromLtrb(
                        $rect->left + $shadow->dx - $grow,
                        $rect->top + $shadow->dy - $grow,
                        $rect->right() + $shadow->dx + $grow,
                        $rect->bottom() + $shadow->dy + $grow,
                    );
                    $acc = self::unionBounds($acc, $a, $b, $c, $d, $e, $f, $local);
                }
            } elseif ($op === self::OP_DRAW_PARAGRAPH) {
                $paragraph = $this->buffer[$base + 1];
                if ($paragraph instanceof Paragraph) {
                    $px = (float) $this->buffer[$base + 3];
                    $py = (float) $this->buffer[$base + 4];
                    $lines = \count($paragraph->lines);
                    $lineH = $lines > 0 ? $paragraph->height / (float) $lines : $paragraph->height;
                    $pad = $lineH * 0.5;
                    if ($pad < 2.0) {
                        $pad = 2.0;
                    }
                    $local = Rect::fromLtrb(
                        $px - $pad,
                        $py - $pad,
                        $px + $paragraph->width + $pad,
                        $py + $paragraph->height + $pad,
                    );
                    $acc = self::unionBounds($acc, $a, $b, $c, $d, $e, $f, $local);
                }
            } elseif ($op === self::OP_BLUR_BACKDROP) {
                $rect = $this->buffer[$base + 2];
                if ($rect instanceof Rect) {
                    $acc = self::unionBounds($acc, $a, $b, $c, $d, $e, $f, $rect);
                }
            } elseif ($op === self::OP_DRAW_LIST) {
                $child = $this->buffer[$base + 1];
                if ($child instanceof self) {
                    $cb = $child->bounds();
                    if ($cb === null) {
                        if ($child->length > 0) {
                            return null;   // 有内容却定不了界 ⇒ 整张不可定界
                        }
                    } else {
                        $acc = self::unionBounds($acc, $a, $b, $c, $d, $e, $f, $cb);
                    }
                }
            } elseif ($op === self::OP_DRAW_LAYER) {
                $layer = $this->buffer[$base + 1];
                if ($layer instanceof Layer) {
                    $lb = $layer->bounds();
                    if ($lb === null) {
                        return null;
                    }
                    $acc = self::unionBounds($acc, $a, $b, $c, $d, $e, $f, $lb);
                }
            }
        }

        return $acc;
    }

    /** 局部矩形按当前仿射求 AABB 后并入累计框 */
    private static function unionBounds(
        ?Rect $acc,
        float $a,
        float $b,
        float $c,
        float $d,
        float $e,
        float $f,
        Rect $r,
    ): Rect {
        $x0 = $r->left;
        $y0 = $r->top;
        $x1 = $r->right();
        $y1 = $r->bottom();

        $ax = $a * $x0 + $c * $y0 + $e;
        $ay = $b * $x0 + $d * $y0 + $f;
        $minX = $ax;
        $maxX = $ax;
        $minY = $ay;
        $maxY = $ay;

        $ax = $a * $x1 + $c * $y0 + $e;
        $ay = $b * $x1 + $d * $y0 + $f;
        if ($ax < $minX) { $minX = $ax; }
        if ($ax > $maxX) { $maxX = $ax; }
        if ($ay < $minY) { $minY = $ay; }
        if ($ay > $maxY) { $maxY = $ay; }

        $ax = $a * $x0 + $c * $y1 + $e;
        $ay = $b * $x0 + $d * $y1 + $f;
        if ($ax < $minX) { $minX = $ax; }
        if ($ax > $maxX) { $maxX = $ax; }
        if ($ay < $minY) { $minY = $ay; }
        if ($ay > $maxY) { $maxY = $ay; }

        $ax = $a * $x1 + $c * $y1 + $e;
        $ay = $b * $x1 + $d * $y1 + $f;
        if ($ax < $minX) { $minX = $ax; }
        if ($ax > $maxX) { $maxX = $ax; }
        if ($ay < $minY) { $minY = $ay; }
        if ($ay > $maxY) { $maxY = $ay; }

        $mapped = Rect::fromLtrb($minX, $minY, $maxX, $maxY);

        return $acc === null ? $mapped : $acc->union($mapped);
    }

    /** 路径外接框：全部控制点取包围盒（贝塞尔曲线在控制多边形内 ⇒ 保守成立）；空路径 ⇒ null */
    private static function pathBounds(Path $path): ?Rect
    {
        $minX = \PHP_FLOAT_MAX;
        $minY = \PHP_FLOAT_MAX;
        $maxX = -\PHP_FLOAT_MAX;
        $maxY = -\PHP_FLOAT_MAX;
        $seen = false;
        foreach ($path->commands() as $cmd) {
            $kind = (int) $cmd[0];
            $n = 2;
            if ($kind === Path::CMD_CUBIC) {
                $n = 6;
            } elseif ($kind === Path::CMD_QUAD) {
                $n = 4;
            } elseif ($kind === Path::CMD_CLOSE) {
                continue;
            }
            for ($k = 0; $k < $n; $k += 2) {
                $x = (float) $cmd[1 + $k];
                $y = (float) $cmd[2 + $k];
                if ($x < $minX) { $minX = $x; }
                if ($x > $maxX) { $maxX = $x; }
                if ($y < $minY) { $minY = $y; }
                if ($y > $maxY) { $maxY = $y; }
                $seen = true;
            }
        }
        if (!$seen) {
            return null;
        }

        return Rect::fromLtrb($minX, $minY, $maxX, $maxY);
    }

    /** 命令流（含嵌套子流与保留层）里有没有某种 op */
    public function containsOp(int $op, int $depth = 0): bool
    {
        if ($depth > 32) {
            return false;
        }
        for ($i = 0, $n = $this->length; $i < $n; $i++) {
            $base = $i * self::SLOTS;
            $cur = (int) $this->buffer[$base];
            if ($cur === $op) {
                return true;
            }
            if ($cur === self::OP_DRAW_LIST) {
                $child = $this->buffer[$base + 1];
                if ($child instanceof self && $child->containsOp($op, $depth + 1)) {
                    return true;
                }
            } elseif ($cur === self::OP_DRAW_LAYER) {
                $layer = $this->buffer[$base + 1];
                if ($layer instanceof Layer && $layer->containsOp($op, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 命令流（含嵌套子流与保留层）里某种 op 的条数 */
    public function countOp(int $op, int $depth = 0): int
    {
        if ($depth > 32) {
            return 0;
        }
        $count = 0;
        for ($i = 0, $n = $this->length; $i < $n; $i++) {
            $base = $i * self::SLOTS;
            $cur = (int) $this->buffer[$base];
            if ($cur === $op) {
                ++$count;
            } elseif ($cur === self::OP_DRAW_LIST) {
                $child = $this->buffer[$base + 1];
                if ($child instanceof self) {
                    $count += $child->countOp($op, $depth + 1);
                }
            } elseif ($cur === self::OP_DRAW_LAYER) {
                $layer = $this->buffer[$base + 1];
                if ($layer instanceof Layer) {
                    $count += $layer->countOp($op, $depth + 1);
                }
            }
        }

        return $count;
    }

    /** 录制结束时命令栈深度必须为 0，否则缓冲复用会把未闭合状态带进下一次回放。 */
    public function assertBalanced(): void
    {
        if ($this->saveDepth !== 0 || $this->clipDepth !== 0 || $this->layerDepth !== 0) {
            Errors::report(sprintf(
                'DisplayList 录制未闭合：save/restore 差 %d、pushClip/popClip 差 %d、pushLayer/popLayer 差 %d',
                $this->saveDepth,
                $this->clipDepth,
                $this->layerDepth
            ));
        }
    }

    /**
     * 把命令流回放到任意画布。
     *
     * ★ 目标是 `RecordingCanvas`（父边界正在录制）时，整张作为一条 `OP_DRAW_LIST`
     *   嵌入，不逐条拷贝；目标是真画布时递归展开到它。这条分流就是 P2 的收益点。
     * ★ 嵌套深度用静态计数守卫：`OP_DRAW_LIST` 经 `$canvas->drawPicture()` 回放，
     *   调用链会重新进本方法，参数传不进（第三方画布也不会转发）。
     */
    public function replay(Canvas $canvas): void
    {
        if ($canvas instanceof RecordingCanvas) {
            $canvas->drawList($this);

            return;
        }
        if (self::$replayDepth >= 32) {
            Errors::report('DisplayList::replay() 嵌套超过 32 层，疑似自引用环');

            return;
        }

        ++self::$replayDepth;
        try {
            $this->replayOps($canvas);
        } finally {
            --self::$replayDepth;
        }
    }

    private function replayOps(Canvas $canvas): void
    {
        for ($i = 0, $n = $this->length; $i < $n; $i++) {
            $base = $i * self::SLOTS;
            $op = $this->buffer[$base];

            if ($op === self::OP_SAVE) {
                $canvas->save();
            } elseif ($op === self::OP_RESTORE) {
                $canvas->restore();
            } elseif ($op === self::OP_TRANSLATE) {
                $canvas->translate((float) $this->buffer[$base + 1], (float) $this->buffer[$base + 2]);
            } elseif ($op === self::OP_PUSH_CLIP) {
                $canvas->pushClip($this->buffer[$base + 1]);
            } elseif ($op === self::OP_PUSH_CLIP_REGION) {
                $region = $this->buffer[$base + 1];
                if ($region instanceof DamageRegion) {
                    $canvas->pushClipRegion($region);
                }
            } elseif ($op === self::OP_POP_CLIP) {
                $canvas->popClip();
            } elseif ($op === self::OP_DRAW_RECT) {
                $canvas->drawRect(
                    $this->buffer[$base + 1],
                    $this->buffer[$base + 2],
                    (float) $this->buffer[$base + 3]
                );
            } elseif ($op === self::OP_DRAW_PARAGRAPH) {
                $canvas->drawParagraph(
                    $this->buffer[$base + 1],
                    $this->buffer[$base + 2],
                    (float) $this->buffer[$base + 3],
                    (float) $this->buffer[$base + 4]
                );
            } elseif ($op === self::OP_DRAW_ELLIPSE) {
                $canvas->drawEllipse(
                    $this->buffer[$base + 1],
                    $this->buffer[$base + 2],
                );
            } elseif ($op === self::OP_DRAW_LINE) {
                $canvas->drawLine(
                    (float) $this->buffer[$base + 1],
                    (float) $this->buffer[$base + 2],
                    (float) $this->buffer[$base + 3],
                    (float) $this->buffer[$base + 4],
                    $this->buffer[$base + 5],
                );
            } elseif ($op === self::OP_DRAW_PATH) {
                $canvas->drawPath(
                    $this->buffer[$base + 1],
                    $this->buffer[$base + 2],
                );
            } elseif ($op === self::OP_DRAW_IMAGE) {
                $canvas->drawImage(
                    $this->buffer[$base + 1],
                    $this->buffer[$base + 2],
                    $this->buffer[$base + 3],
                );
            } elseif ($op === self::OP_DRAW_SHADOW) {
                $canvas->drawShadow($this->buffer[$base + 1]);
            } elseif ($op === self::OP_LAYER_PUSH) {
                $canvas->pushLayer((float) $this->buffer[$base + 1]);
            } elseif ($op === self::OP_LAYER_POP) {
                $canvas->popLayer();
            } elseif ($op === self::OP_PUSH_CLIP_PATH) {
                $canvas->pushClipPath($this->buffer[$base + 1]);
            } elseif ($op === self::OP_BLUR_BACKDROP) {
                // 一次性操作，不动任何深度计数（不是层栈）。
                $canvas->blurBackdrop(
                    (float) $this->buffer[$base + 1],
                    $this->buffer[$base + 2],
                );
            } elseif ($op === self::OP_TRANSFORM) {
                $canvas->transform($this->buffer[$base + 1]);
            } elseif ($op === self::OP_DRAW_LIST) {
                $child = $this->buffer[$base + 1];
                if ($child instanceof self) {
                    // 走画布的 drawPicture：命中设备光栅缓存时整张按位图合成，不逐条重放。
                    $canvas->drawPicture($child);
                }
            } elseif ($op === self::OP_DRAW_LAYER) {
                $this->buffer[$base + 1]->replay($canvas);
            } else {
                Errors::report(sprintf(
                    'DisplayList::replay() 遇到未处理的 op %d —— 新增 OP_* 后必须补 replay() 分支',
                    (int) $op,
                ));
            }
        }
    }
}
