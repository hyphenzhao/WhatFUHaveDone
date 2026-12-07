<?php
/**
 * Review Dashboard — trends, daily detail and AI analysis.
 */
$page_title = '数据复盘';
$current_page = 'review';
$page_content = <<<HTML
<div class="review-page">
    <header class="review-page-header">
        <div>
            <div class="review-eyebrow">PERSONAL REVIEW</div>
            <h2>📊 数据复盘</h2>
            <p>把每天的推进、成果、计划和心情放在同一条时间线上。</p>
        </div>
        <div class="review-period-switch" aria-label="选择复盘周期">
            <button type="button" class="active" data-review-mode="week">自然周</button>
            <button type="button" data-review-mode="month">自然月</button>
            <button type="button" data-review-mode="rolling_7">近 7 天</button>
            <button type="button" data-review-mode="rolling_30">近 30 天</button>
        </div>
    </header>

    <div class="review-period-toolbar" aria-label="切换具体周期">
        <button type="button" class="review-period-nav" id="reviewPreviousPeriod">← 上一周</button>
        <div class="review-period-label">
            <strong id="reviewPeriodTitle">正在读取...</strong>
            <span id="reviewPeriodLabel"></span>
        </div>
        <div class="review-period-actions">
            <button type="button" class="review-period-current" id="reviewCurrentPeriod">回到本周</button>
            <button type="button" class="review-period-nav" id="reviewNextPeriod">下一周 →</button>
        </div>
    </div>

    <section class="review-kpis" aria-label="周期摘要">
        <article class="review-kpi">
            <span>推进事项</span>
            <strong id="reviewWorkCount">—</strong>
            <small id="reviewWorkDelta">与上周期比较</small>
        </article>
        <article class="review-kpi">
            <span>产生成果</span>
            <strong id="reviewResultCount">—</strong>
            <small id="reviewResultDelta">与上周期比较</small>
        </article>
        <article class="review-kpi">
            <span>平均心情</span>
            <strong id="reviewMoodAverage">—</strong>
            <small id="reviewMoodDays">记录天数</small>
        </article>
        <article class="review-kpi">
            <span>计划兑现率</span>
            <strong id="reviewPlanRate">—</strong>
            <small id="reviewPlanCount">计划完成情况</small>
        </article>
    </section>

    <section class="review-archive-section">
        <div class="review-section-heading">
            <div>
                <div class="review-eyebrow">SUMMARY ARCHIVE</div>
                <h3>周期总结入口</h3>
                <p>按自然周或自然月回看；带“已生成”的周期可直接打开 LLM 总结。</p>
            </div>
        </div>
        <div class="review-archive-columns">
            <article>
                <h4>自然周总结</h4>
                <div class="review-archive-list" id="reviewArchiveWeeks"><span class="review-muted">正在读取...</span></div>
            </article>
            <article>
                <h4>自然月总结</h4>
                <div class="review-archive-list" id="reviewArchiveMonths"><span class="review-muted">正在读取...</span></div>
            </article>
        </div>
    </section>

    <section class="review-ai-section">
        <div class="review-section-heading">
            <div>
                <div class="review-eyebrow">PHASE 2 · BAZI × QUQU</div>
                <h3>✨ 四柱 × 曲曲周期复盘</h3>
                <p>用真实日志打底，以四柱节奏作文化参照，再用曲曲视角拆出现实行动。</p>
            </div>
            <button type="button" class="btn btn-primary" id="reviewGenerateAi">生成本周期总结</button>
        </div>
        <div class="review-ai-notice">命理仅供传统文化研究与自我观察；曲曲表达为基于公开内容的风格模拟，不代表本人观点。</div>
        <div class="review-ai-meta" id="reviewAiMeta"></div>
        <div class="review-ai-report" id="reviewAiReport">
            <div class="review-empty">尚未生成本周期分析。</div>
        </div>
    </section>

    <section class="review-chart-section">
        <div class="review-section-heading">
            <div>
                <h3>每日推进量</h3>
                <p>柱形按主要标签堆叠，圆点表示当天成果数。</p>
            </div>
            <div class="review-chart-legend" id="reviewTagLegend"></div>
        </div>
        <div class="review-chart" id="reviewWorkChart" aria-live="polite"></div>
    </section>

    <section class="review-chart-section">
        <div class="review-section-heading">
            <div>
                <h3>心情变化</h3>
                <p>未填写的日期保留为空缺，不按低分计算。</p>
            </div>
            <div class="review-mood-scale">😔 1　😐 3　😄 5</div>
        </div>
        <div class="review-chart review-mood-chart" id="reviewMoodChart" aria-live="polite"></div>
    </section>

    <section class="review-detail-section">
        <div class="review-section-heading">
            <div>
                <h3>每日明细</h3>
                <p>展开日期，查看当天具体推进、计划、成果和心情。</p>
            </div>
        </div>
        <div class="review-day-list" id="reviewDayList"></div>
    </section>

</div>
HTML;

require __DIR__ . '/../components/layout.php';
