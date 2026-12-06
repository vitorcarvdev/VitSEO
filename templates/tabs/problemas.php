<?php if (!empty($previous)): ?>
    <?php
    $cmp = \VitSeo\Support\ReportUi::compare($previous, $report->findings);
    $delta = $report->score - $cmp['score_before'];
    $deltaText = abs($delta) < 0.05 ? 'sem mudança' : ($delta > 0 ? '+' : '−') . number_format(abs($delta), 1, ',', '');
    ?>
    <section class="compare" aria-label="Comparação com o teste anterior">
        <h2>Comparação com o teste anterior</h2>
        <p class="muted">Teste de <?= e($cmp['at']) ?> · nota <?= e(\VitSeo\Support\Format::score($cmp['score_before'])) ?> → <strong><?= e(\VitSeo\Support\Format::score($report->score)) ?></strong> (<?= e($deltaText) ?>)</p>
        <div class="metric-grid">
            <article class="metric metric--ok"><p class="metric-label">Resolvidos</p><p class="metric-value"><?= e((string) count($cmp['resolved'])) ?></p></article>
            <article class="metric metric--<?= $cmp['pending'] === [] ? 'ok' : 'warn' ?>"><p class="metric-label">Ainda pendentes</p><p class="metric-value"><?= e((string) count($cmp['pending'])) ?></p></article>
            <article class="metric metric--<?= $cmp['new'] === [] ? 'ok' : 'bad' ?>"><p class="metric-label">Novos</p><p class="metric-value"><?= e((string) count($cmp['new'])) ?></p></article>
        </div>
        <?php foreach (['resolved' => 'Resolvidos desde o teste anterior', 'pending' => 'Ainda pendentes', 'new' => 'Novos neste teste'] as $key => $label): ?>
            <?php if ($cmp[$key] !== []): ?>
                <details class="compare-list"<?= $key !== 'resolved' ? ' open' : '' ?>>
                    <summary><?= e($label) ?> (<?= e((string) count($cmp[$key])) ?>)</summary>
                    <ul>
                        <?php foreach ($cmp[$key] as $title): ?>
                            <li><?= e($title) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>
        <?php endforeach; ?>
        <p class="muted">A comparação considera os itens que entram no prompt “Ajustar com IA”. Itens de velocidade variam entre execuções do PageSpeed.</p>
    </section>
<?php endif; ?>
<div class="section-intro">
    <p>Cada item traz a evidência coletada e a classificação. Recomendação não é o mesmo que erro comprovado. Itens não verificáveis ficam nas abas correspondentes.</p>
    <ul class="legend">
        <li><span class="pill pill--comprovado">Comprovado</span> evidência objetiva desta coleta</li>
        <li><span class="pill pill--recomendacao">Recomendação</span> boa prática ou oportunidade</li>
        <li><span class="pill pill--informativo">Informativo</span> dado útil, sem penalização</li>
        <li><span class="pill pill--risco_potencial">Risco potencial</span> indício, não confirmação visual</li>
    </ul>
</div>
<?php
$groups = [
    'critico' => ['Críticos', 'bad', 'Nenhum problema crítico', 'ok'],
    'importante' => ['Importantes', 'alert', 'Nenhum problema importante', 'ok'],
    'melhoria' => ['Melhorias', 'warn', 'Nenhuma melhoria registrada', 'info'],
    'informativo' => ['Informativos', 'info', 'Nenhum informativo neste grupo', 'info'],
];
foreach ($groups as $key => [$label, $tone, $empty, $emptyTone]):
    $items = $report->groups[$key];
?>
    <h2 class="group-title">
        <?= e($label) ?>
        <?php if ($items !== []): ?>
            <span class="count-badge count-badge--<?= e($tone) ?>"><?= e((string) count($items)) ?></span>
        <?php endif; ?>
    </h2>
    <?php if ($items === []): ?>
        <p class="empty-state empty-state--<?= e($emptyTone) ?>">
            <?php partial('partials/icon', ['tone' => $emptyTone]); ?>
            <span><?= e($empty) ?></span>
        </p>
    <?php else: ?>
        <?php foreach ($items as $finding): ?>
            <?php partial('partials/finding', ['finding' => $finding]); ?>
        <?php endforeach; ?>
    <?php endif; ?>
<?php endforeach; ?>

<details class="score-details">
    <summary>Como a nota <?= e(\VitSeo\Support\Format::score($report->score)) ?> foi calculada</summary>
    <p>A nota parte de <?= e(\VitSeo\Support\Format::score((float) $report->scoreDetails['start'])) ?>. Problemas comprovados reduzem a nota. Recomendações e riscos potenciais têm teto de <?= e(number_format((float) $report->scoreDetails['recommendation_cap'], 1, ',', '')) ?> ponto. Informativos e itens não verificáveis não reduzem.</p>
    <?php if ($report->scoreDetails['lines'] === []): ?>
        <p>Nenhum desconto aplicado.</p>
    <?php else: ?>
        <ul>
            <?php foreach ($report->scoreDetails['lines'] as $line): ?>
                <li><?= e($line['title']) ?> · −<?= e(number_format((float) $line['weight'], 2, ',', '')) ?> · <?= e(label_classification($line['classification'])) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if (!empty($report->scoreDetails['category_caps'])): ?>
        <p>Velocidade e varredura do site têm teto de desconto de <?= e(number_format((float) $report->scoreDetails['category_caps']['velocidade'], 1, ',', '')) ?> ponto(s) cada, para que uma lista longa de itens não zere a nota.</p>
    <?php endif; ?>
    <p>Pesos completos em <code>config/scoring.php</code>.</p>
</details>
