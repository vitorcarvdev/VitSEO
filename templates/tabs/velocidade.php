<?php
use VitSeo\Support\Format;
use VitSeo\Support\ReportUi;

$data = $report->performance;
$timings = $data['timings'];
$seconds = (float) ($timings['total'] ?? 0);
$pace = ReportUi::httpPace($seconds);
$encoding = is_string($data['content_encoding']) && $data['content_encoding'] !== '' ? $data['content_encoding'] : 'não detectada';
$httpTone = $data['status'] === 200 ? 'ok' : ($data['status'] >= 500 || in_array($data['status'], [404, 410], true) ? 'bad' : 'alert');
$ps = $data['pagespeed'] ?? null;
?>
<?php if (is_array($ps)): ?>
    <h2>PageSpeed Insights (celular)</h2>
    <?php if (empty($ps['available'])): ?>
        <div class="callout"><p><?= e((string) ($ps['error'] ?? 'O PageSpeed não respondeu.')) ?></p></div>
    <?php else: ?>
        <div class="summary-band">
            <?php partial('partials/gauge', [
                'value' => (string) $ps['score'],
                'ratio' => $ps['score'] / 100,
                'tone' => $ps['tone'],
                'label' => 'Nota de desempenho no celular ' . $ps['score'] . ' de 100 no PageSpeed Insights.',
            ]); ?>
            <div>
                <p class="summary-kicker">Nota de desempenho (Lighthouse)</p>
                <p class="summary-title"><span><?= e((string) $ps['score']) ?>/100</span></p>
                <p class="muted"><?= e($ps['note']) ?></p>
            </div>
        </div>
        <?php if ($ps['metrics'] !== []): ?>
            <div class="metric-grid">
                <?php foreach ($ps['metrics'] as $metric): ?>
                    <article class="metric metric--<?= e($metric['tone']) ?>">
                        <p class="metric-label"><?= e($metric['label']) ?></p>
                        <p class="metric-value"><?= e($metric['value']) ?></p>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($ps['field'])): ?>
            <h3>Dados reais de visitantes (Chrome UX Report, 28 dias)</h3>
            <ul class="chip-list">
                <?php foreach ($ps['field'] as $field): ?>
                    <li><?= e($field['name']) ?> <span><?= e($field['value']) ?> · <?= e(['FAST' => 'bom', 'AVERAGE' => 'a melhorar', 'SLOW' => 'lento'][$field['category']] ?? strtolower($field['category'])) ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($ps['opportunities'] !== []): ?>
            <h3>Itens do PageSpeed e a régua do VitSEO</h3>
            <p class="muted">Só viram alerta os itens acima dos limites de <code>config/rules.json</code>. Os demais aparecem aqui como dado, sem selo de problema.</p>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Item</th><th>Detalhe</th><th>Economia</th><th>Situação</th><th>No prompt da IA</th></tr></thead>
                    <tbody>
                        <?php foreach ($ps['opportunities'] as $item): ?>
                            <tr>
                                <td><?= e($item['title']) ?></td>
                                <td><?= e($item['display']) ?></td>
                                <td><?php
                                    $saving = [];
                                    if ($item['savings_ms'] > 0) {
                                        $saving[] = number_format($item['savings_ms'] / 1000, 1, ',', '') . ' s';
                                    }
                                    if ($item['savings_bytes'] > 0) {
                                        $saving[] = Format::bytes((int) $item['savings_bytes']);
                                    }
                                    echo $saving === [] ? '—' : e(implode(' · ', $saving));
                                ?></td>
                                <td><?= e((string) ($item['status'] ?? '')) ?></td>
                                <td><?= ($item['status'] ?? '') === 'alerta' ? ($item['fixable'] ? 'sim' : 'não (servidor/hospedagem)') : 'não' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if (!empty($ps['third_party'])): ?>
            <h3>Scripts de terceiros (informativo)</h3>
            <p class="muted">Medição, anúncio, segurança e atendimento. Não afetam a nota e não entram no prompt “Ajustar com IA”. Só viram alerta se o mesmo script estiver duplicado.</p>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Recurso</th><th>Tamanho</th><th>Como foi identificado</th></tr></thead>
                    <tbody>
                        <?php foreach ($ps['third_party'] as $third): ?>
                            <tr>
                                <td><?= e($third['label']) ?></td>
                                <td><?= $third['bytes'] > 0 ? e(Format::bytes((int) $third['bytes'])) : '—' ?></td>
                                <td><?= e($third['how']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    <?php endif; ?>
    <hr>
    <h2>Requisição HTTP feita pelo VitSEO</h2>
<?php endif; ?>
<div class="summary-band">
    <?php partial('partials/gauge', [
        'value' => ReportUi::compactSeconds($seconds),
        'ratio' => $pace['ratio'],
        'tone' => $pace['tone'],
        'label' => 'Tempo da requisição HTTP ' . ReportUi::compactSeconds($seconds) . ', ' . $pace['label'],
    ]); ?>
    <div>
        <p class="summary-kicker">Classificação HTTP</p>
        <p class="summary-title">
            <?php partial('partials/icon', ['tone' => $pace['tone']]); ?>
            <span><?= e($pace['label']) ?></span>
        </p>
        <p class="muted">O arco acompanha o tempo medido. O valor no centro é esse tempo, não uma nota de PageSpeed.</p>
    </div>
</div>

<div class="metric-grid">
    <article class="metric">
        <p class="metric-label">Tempo da requisição</p>
        <p class="metric-value"><?= e(ReportUi::compactSeconds($seconds)) ?></p>
    </article>
    <article class="metric">
        <p class="metric-label">TTFB aproximado</p>
        <p class="metric-value"><?= e(Format::seconds((float) ($timings['starttransfer'] ?? 0))) ?></p>
    </article>
    <article class="metric">
        <p class="metric-label">Tamanho do HTML</p>
        <p class="metric-value"><?= e(Format::bytes((int) $data['html_bytes'])) ?></p>
    </article>
    <article class="metric metric--<?= e($httpTone) ?>">
        <p class="metric-label">Status HTTP</p>
        <p class="metric-value"><?= e((string) $data['status']) ?></p>
    </article>
    <article class="metric">
        <p class="metric-label">Compressão</p>
        <p class="metric-value"><?= e($encoding) ?></p>
    </article>
    <article class="metric">
        <p class="metric-label">Servidor / CDN</p>
        <p class="metric-value"><?= e(ReportUi::infraLabel($data['infra'])) ?></p>
    </article>
    <article class="metric metric--<?= e($pace['tone']) ?>">
        <p class="metric-label">Classificação HTTP</p>
        <p class="metric-value"><?= e($pace['label']) ?></p>
    </article>
</div>

<div class="callout">
    <p>Esta medição representa a requisição HTTP realizada pelo servidor do VitSEO. Não substitui PageSpeed/Lighthouse nem Core Web Vitals.</p>
</div>

<h2>Faixas do arco</h2>
<dl class="facts">
    <div><dt>Até 1,5 s</dt><dd>Excelente</dd></div>
    <div><dt>Acima de 1,5 s até 2,5 s</dt><dd>Bom</dd></div>
    <div><dt>Acima de 2,5 s até 4,5 s</dt><dd>Regular</dd></div>
    <div><dt>Acima de 4,5 s</dt><dd>Lento</dd></div>
</dl>
<p class="muted">O tempo até o primeiro byte é o <code>starttransfer_time</code> do cURL nesta máquina, não o TTFB medido no navegador do visitante.</p>

<h2>Detalhes da requisição</h2>
<dl class="facts">
    <div><dt>Resolução DNS</dt><dd><?= e(Format::seconds((float) $data['dns_seconds'])) ?></dd></div>
    <div><dt>Conexão TCP</dt><dd><?= e(Format::seconds((float) ($timings['connect'] ?? 0))) ?></dd></div>
    <div><dt>TLS</dt><dd><?= e(Format::seconds(max(0, (float) ($timings['appconnect'] ?? 0) - (float) ($timings['connect'] ?? 0)))) ?></dd></div>
    <div><dt>Bytes transferidos</dt><dd><?= e(Format::bytes((int) $data['bytes_downloaded'])) ?></dd></div>
    <div><dt>HTML decodificado</dt><dd><?= e(Format::bytes((int) $data['html_bytes'])) ?></dd></div>
    <div><dt>Content-Type</dt><dd><?= e($data['content_type'] ?? 'não informado') ?></dd></div>
    <div><dt>CSS no HTML</dt><dd><?= e((string) $data['resources']['css']) ?></dd></div>
    <div><dt>JS no HTML</dt><dd><?= e((string) $data['resources']['js']) ?></dd></div>
    <div><dt>Imagens no HTML</dt><dd><?= e((string) $data['resources']['images']) ?></dd></div>
</dl>
<h2>Servidor e CDN</h2>
<p class="muted">Inferência apenas pelos headers recebidos.</p>
<ul>
    <?php foreach ($data['infra'] as $note): ?>
        <li><?= e($note) ?></li>
    <?php endforeach; ?>
</ul>
<?php if ($data['redirects'] !== []): ?>
    <h2>Redirecionamentos seguidos</h2>
    <ol>
        <?php foreach ($data['redirects'] as $url): ?>
            <li><?= e($url) ?></li>
        <?php endforeach; ?>
    </ol>
<?php endif; ?>
<?php if (!is_array($ps)): ?>
    <p class="muted">Marque “Medir velocidade no celular” na tela inicial para incluir a nota e os itens do PageSpeed Insights.</p>
<?php endif; ?>
