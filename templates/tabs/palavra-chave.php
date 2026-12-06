<?php
use VitSeo\Support\Format;
$data = $report->keywords;
$focus = $data['focus'] ?? null;
$statusLabel = ['exata' => 'Expressão exata', 'parcial' => 'Só parte das palavras', 'ausente' => 'Ausente', 'nao_se_aplica' => 'Não se aplica'];
$statusPill = ['exata' => 'informativo', 'parcial' => 'recomendacao', 'ausente' => 'importante', 'nao_se_aplica' => 'nao_verificavel'];
?>
<?php if (is_array($focus)): ?>
    <h2>Palavra-chave principal: <?= e($focus['keyword']) ?></h2>
    <div class="callout"><p>A palavra-chave foi informada por você. O VitSEO confere onde ela aparece no HTML desta página; os itens ausentes entram no prompt “Ajustar com IA”.</p></div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>Onde</th><th>Situação</th><th>Detalhe</th></tr>
            </thead>
            <tbody>
                <?php foreach ($focus['rows'] as $row): ?>
                    <tr>
                        <td><?= e($row['label']) ?></td>
                        <td><span class="pill pill--<?= e($statusPill[$row['status']] ?? 'informativo') ?>"><?= e($statusLabel[$row['status']] ?? $row['status']) ?></span></td>
                        <td><?= e($row['detail']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<div class="callout"><p><?= e($data['note']) ?></p></div>
<div class="metric-grid">
    <article class="metric">
        <p class="metric-label">Termos mais frequentes</p>
        <p class="metric-value"><?= e((string) count($data['terms'])) ?></p>
    </article>
    <article class="metric">
        <p class="metric-label">Tokens considerados</p>
        <p class="metric-value"><?= e((string) $data['total_tokens']) ?></p>
    </article>
</div>
<?php if ($data['terms'] !== []): ?>
    <h2>Termos mais frequentes no conteúdo analisado</h2>
    <ul class="chip-list">
        <?php foreach ($data['terms'] as $term): ?>
            <li><?= e($term['term']) ?> <span><?= e((string) $term['abs']) ?></span></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($data['terms'] === []): ?>
    <p class="empty">Não houve termos suficientes depois da limpeza do texto.</p>
<?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Termo</th>
                    <th>Frequência</th>
                    <th>Relativa</th>
                    <th>Title</th>
                    <th>H1</th>
                    <th>Headings</th>
                    <th>Corpo</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($data['terms'] as $term): ?>
                    <tr>
                        <td><?= e($term['term']) ?></td>
                        <td><?= e((string) $term['abs']) ?></td>
                        <td><?= e(Format::percent((float) $term['rel'])) ?></td>
                        <td><?= $term['in_title'] ? 'sim' : 'não' ?></td>
                        <td><?= $term['in_h1'] ? 'sim' : 'não' ?></td>
                        <td><?= $term['in_headings'] ? 'sim' : 'não' ?></td>
                        <td><?= $term['in_body'] ? 'sim' : 'não' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
