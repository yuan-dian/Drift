<?php
declare(strict_types=1);

/**
 * 机制见证（变异自证）注册表 —— 由 `tools/mutation-check.php` 读取，不进自动验证门。
 *
 * 每条 `test` 必须是 `tests/Mutation` 受检文件里的测试方法（`Class::method`）：
 *   - 带 `edits`：Executable。按序应用 `src/` 下锚点（from 须恰好命中 1 次）后
 *     单独跑该判据，**必须变红**（非 0 退出）；跑完无论结果都还原。
 *   - 带 `diagnostic`：注明不能做源码变异（或为何不需要）的理由。
 *   - 受检文件里没登记的方法 = Unclassified，由 runner 列出（`--strict` 下算失败）。
 *
 * ★ 首批只接 4 个类；新接入的类走「先列 Unclassified 清单、再逐批补」。
 *   锚点漂移（源码重构）会报 error 而不是静默跳过 —— 那是更新注册表的信号。
 */

return [
    'files' => [
        'tests/Unit/Layout/VisualWritePointTest.php',
        'tests/Unit/Input/GestureArenaTest.php',
        'tests/Feature/Input/LongPressDoubleTapTest.php',
        'tests/Feature/Rendering/CanvasSurfaceTest.php',
    ],
    'entries' => [
        // ── VisualWritePointTest：写点失效审计 ──────────────────────────────
        [
            'test' => 'Drift\Dev\Tests\Unit\Layout\VisualWritePointTest::testInteractionChangeMarksPaintOnlyWhenChanged',
            'edits' => [
                [
                    'file' => 'src/Layout/RenderObject.php',
                    'from' => '        if ($this->pipelineRef !== null) {
            $this->markPaintChanged();
        }',
                    'to' => '        if ($this->pipelineRef !== null) {
        }',
                ],
            ],
        ],
        [
            'test' => 'Drift\Dev\Tests\Unit\Layout\VisualWritePointTest::testConstructorInteractionDoesNotTouchDetachedPipeline',
            'edits' => [
                [
                    'file' => 'src/Layout/RenderObject.php',
                    'from' => '        if ($this->pipelineRef !== null) {
            $this->markPaintChanged();
        }',
                    'to' => '        $this->markPaintChanged();',
                ],
            ],
        ],

        // ── GestureArenaTest：竞技场胜负 / 取消 / 时间裁决 ─────────────────
        [
            'test' => 'Drift\Dev\Tests\Unit\Input\GestureArenaTest::testUpDoesNotDecideDragByDisplacement',
            'edits' => [
                [
                    'file' => 'src/Input/GestureArena.php',
                    'from' => '        $this->decide($x, $y, $nowMs, false);',
                    'to' => '        $this->decide($x, $y, $nowMs, true);',
                ],
            ],
        ],
        [
            'test' => 'Drift\Dev\Tests\Unit\Input\GestureArenaTest::testLeaveCancelsWithoutPickingAWinner',
            'edits' => [
                [
                    'file' => 'src/Input/GestureArena.php',
                    'from' => '    public function leave(): void
    {
        $this->closed = true;
    }',
                    'to' => '    public function leave(): void
    {
        if ($this->members !== []) {
            $this->members[0]->win($this->lastX, $this->lastY);
        }
        $this->closed = true;
    }',
                ],
            ],
        ],
        [
            'test' => 'Drift\Dev\Tests\Unit\Input\GestureArenaTest::testUpAtDeadlineStillLetsLongPressWin',
            'edits' => [
                [
                    'file' => 'src/Input/GestureArena.php',
                    'from' => '        $this->decide($x, $y, $nowMs, false);
        if ($this->closed) {',
                    'to' => '        if ($this->closed) {',
                ],
            ],
        ],
        [
            'test' => 'Drift\Dev\Tests\Unit\Input\GestureArenaTest::testLongPressWinsOnPollAndDeadlineIsExposed',
            'edits' => [
                [
                    'file' => 'src/Input/GestureRecognizer.php',
                    'from' => '                => $elapsedMs >= $holdMs && $dx * $dx + $dy * $dy <= $sq,',
                    'to' => '                => $elapsedMs > $holdMs && $dx * $dx + $dy * $dy <= $sq,',
                ],
            ],
        ],

        // ── LongPressDoubleTapTest：双击配对 / 挂起取消 / armed 清理 ───────
        [
            'test' => 'Drift\Dev\Tests\Feature\Input\LongPressDoubleTapTest::testDoubleTapReplacesSingleTap',
            'edits' => [
                [
                    'file' => 'src/App/InputRouter.php',
                    'from' => '                    if ($isSecondTap) {
                        $this->doubleTapArmed = $pendingBeforeDown[\'doubleTap\'];
                    }',
                    'to' => '                    if ($isSecondTap) {
                        $this->doubleTapArmed = null;
                    }',
                ],
            ],
        ],
        [
            'test' => 'Drift\Dev\Tests\Feature\Input\LongPressDoubleTapTest::testSingleTapFiresAfterDoubleTapWindowExpires',
            'edits' => [
                [
                    'file' => 'src/App/InputRouter.php',
                    'from' => '        if ($this->pendingTap !== null && $nowMs >= $this->pendingTap[\'dueMs\']) {',
                    'to' => '        if ($this->pendingTap !== null && $nowMs > $this->pendingTap[\'dueMs\']) {',
                ],
            ],
        ],
        [
            'test' => 'Drift\Dev\Tests\Feature\Input\LongPressDoubleTapTest::testOverlayDownCancelsPendingSingleTap',
            'edits' => [
                [
                    'file' => 'src/App/InputRouter.php',
                    'from' => '        $pendingBeforeDown = $event->isDown() ? $this->pendingTap : null;
        if ($event->isDown()) {
            $this->cancelPendingTap();
        }',
                    'to' => '        $pendingBeforeDown = $event->isDown() ? $this->pendingTap : null;',
                ],
            ],
        ],
        [
            'test' => 'Drift\Dev\Tests\Feature\Input\LongPressDoubleTapTest::testLongPressClearsArmedDoubleTap',
            'edits' => [
                [
                    'file' => 'src/App/InputRouter.php',
                    'from' => '                function (float $x, float $y) use ($handler): void {
                    $this->doubleTapArmed = null;
                    $handler($x, $y);
                }',
                    'to' => '                function (float $x, float $y) use ($handler): void {
                    $handler($x, $y);
                }',
                ],
            ],
        ],

        // ── CanvasSurfaceTest：唯一表面生命周期 ────────────────────────────
        [
            'test' => 'Drift\Dev\Tests\Feature\Rendering\CanvasSurfaceTest::testSoftBackendPassesCanvasAndSize',
            'edits' => [
                [
                    'file' => 'src/Rendering/CanvasSurface.php',
                    'from' => '        $this->width = $width;
        $this->height = $height;
        $this->dpr = $dpr;',
                    'to' => '        $this->width = $height;
        $this->height = $width;
        $this->dpr = $dpr;',
                ],
            ],
        ],
        [
            'test' => 'Drift\Dev\Tests\Feature\Rendering\CanvasSurfaceTest::testReleaseDisposesCanvasAndClearsRasterCache',
            'edits' => [
                [
                    'file' => 'src/Rendering/CanvasSurface.php',
                    'from' => '        $this->releaseCanvas();
        $this->rasterCache->clear();',
                    'to' => '        $this->releaseCanvas();',
                ],
            ],
        ],
        [
            'test' => 'Drift\Dev\Tests\Feature\Rendering\CanvasSurfaceTest::testEndFrameReleasesWhenPresenterThrows',
            'edits' => [
                [
                    'file' => 'src/Rendering/CanvasSurface.php',
                    'from' => '        } catch (\Throwable $e) {
            $this->releaseCanvas();
            throw $e;',
                    'to' => '        } catch (\Throwable $e) {
            throw $e;',
                ],
            ],
        ],
    ],
];
