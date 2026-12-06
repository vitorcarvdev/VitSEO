<?php
$site = $report->site;
?>
<?php if (empty($site['ran'])): ?>
    <p class="empty">A varredura não foi executada. Marque “Varrer o site pelo sitemap” na tela inicial para analisar todas as páginas.</p>
<?php else: ?>
    <div class="callout"><p><?= e((string) ($site['note'] ?? '')) ?></p></div>
    <?php if (empty($site['rows'])): ?>
        <p class="empty">Nenhuma página foi analisada.</p>
    <?php else: ?>
        <div class="metric-grid">
            <article class="metric"><p class="metric-label">Páginas no sitemap</p><p class="metric-value"><?= e((string) ($site['listed'] ?? 0)) ?></p></article>
            <article class="metric"><p class="metric-label">Páginas analisadas</p><p class="metric-value"><?= e((string) $site['crawled']) ?></p></article>
            <article class="metric"><p class="metric-label">Links quebrados</p><p class="metric-value"><?= e((string) count($site['broken_links'])) ?></p></article>
            <article class="metric"><p class="metric-label">Tempo</p><p class="metric-value"><?= e(number_format((float) $site['seconds'], 0, ',', '')) ?> s</p></article>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr><th>Página</th><th>HTTP</th><th>Title</th><th>Description</th><th>H1</th><th>Palavras</th><th>Imagens sem alt</th><th>Alt vazio</th><th>Indexação</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($site['rows'] as $row): ?>
                        <?php
                        $path = (string) (parse_url($row['url'], PHP_URL_PATH) ?: '/');
                        $status = $row['status'] === 0 ? 'falha' : (string) $row['status'];
                        ?>
                        <tr>
                            <td title="<?= e($row['url']) ?>"><?= e($path) ?></td>
                            <td><?= e($status) ?><?= $row['location'] !== '' ? ' → ' . e($row['location']) : '' ?></td>
                            <?php if ($row['html']): ?>
                                <td><?= $row['title'] === '' ? 'ausente' : e((string) mb_strlen($row['title'])) . ' car.' ?></td>
                                <td><?= $row['description'] === '' ? 'ausente' : e((string) mb_strlen($row['description'])) . ' car.' ?></td>
                                <td><?= e((string) $row['h1']) ?></td>
                                <td><?= e((string) $row['words']) ?></td>
                                <td><?= e((string) $row['no_alt']) ?> de <?= e((string) $row['images']) ?></td>
                                <td><?= e((string) $row['empty_alt']) ?></td>
                                <td><?= $row['noindex'] ? 'noindex' : 'indexável' ?></td>
                            <?php else: ?>
                                <td colspan="7"><?= e($row['error'] !== '' ? $row['error'] : 'não é uma página HTML') ?></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php $blog = $site['blog'] ?? null; ?>
    <?php if (is_array($blog) && (!empty($blog['available']) || !empty($blog['sample']))): ?>
        <h2>Blog</h2>
        <?php if (!empty($blog['available'])): ?>
            <p class="muted">Dados da API pública do WordPress<?= $blog['posts_total'] !== null ? ' · ' . e((string) $blog['posts_total']) . ' artigos' : '' ?><?= $blog['tags_total'] !== null ? ' · ' . e((string) $blog['tags_total']) . ' tags' : '' ?> · <?= e((string) count($blog['categories'])) ?> categorias.</p>
            <ul class="chip-list">
                <?php foreach ($blog['categories'] as $category): ?>
                    <li><?= e($category['name']) ?> <span><?= e((string) $category['count']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if (!empty($blog['sample'])): ?>
            <p class="muted">Amostra de <?= e((string) $blog['sample']['posts']) ?> artigos: <?= e((string) $blog['sample']['without_whatsapp']) ?> sem link de WhatsApp · <?= e((string) $blog['sample']['without_author']) ?> sem autor nos dados estruturados · <?= e((string) $blog['sample']['without_article_schema']) ?> sem dados de artigo.</p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (!empty($site['broken_links'])): ?>
        <h2>Links internos quebrados</h2>
        <ul>
            <?php foreach ($site['broken_links'] as $link): ?>
                <li><?= e($link['url']) ?> <span class="muted">(na página <?= e($link['from']) ?>)</span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if (!empty($site['malformed_links'])): ?>
        <h2>Links com endereço malformado</h2>
        <ul>
            <?php foreach (array_slice($site['malformed_links'], 0, 30) as $link): ?>
                <li><code><?= e($link['href']) ?></code> — <?= e($link['reason']) ?> <span class="muted">(em <?= e((string) count($link['pages'])) ?> página(s), por exemplo <?= e($link['pages'][0]) ?>)</span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
<?php endif; ?>
