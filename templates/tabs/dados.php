<?php
$data = $report->official;
$statusLabel = ['ok' => 'Confere', 'divergente' => 'Divergente', 'ausente' => 'Não encontrado', 'nao_se_aplica' => 'Não citado'];
$statusPill = ['ok' => 'informativo', 'divergente' => 'importante', 'ausente' => 'recomendacao', 'nao_se_aplica' => 'nao_verificavel'];
?>
<?php if (empty($data['rows'])): ?>
    <p class="empty">Nenhum dado oficial foi informado. Preencha “Dados oficiais do negócio” na tela inicial para comparar com o que o site publica e gerar o JSON-LD.</p>
<?php else: ?>
    <div class="callout"><p>Os dados oficiais foram informados por você. O VitSEO compara com o texto e os links de <?= e((string) $data['pages']) ?> página(s) analisada(s). As divergências entram no prompt “Ajustar com IA”.</p></div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Dado</th><th>Oficial</th><th>No site</th><th>Situação</th></tr></thead>
            <tbody>
                <?php foreach ($data['rows'] as $row): ?>
                    <tr>
                        <td><?= e($row['label']) ?></td>
                        <td><?= e($row['official']) ?></td>
                        <td><?= e($row['found']) ?></td>
                        <td><span class="pill pill--<?= e($statusPill[$row['status']] ?? 'informativo') ?>"><?= e($statusLabel[$row['status']] ?? $row['status']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <h2>JSON-LD de negócio local pronto</h2>
    <p class="muted">Gerado só com os dados informados<?= empty($data['schema_hours']) && $data['official']['hours'] !== '' ? '. O horário não pôde ser interpretado e ficou de fora; revise o texto ou acrescente manualmente' : '' ?>. Valide no Teste de Pesquisa Aprimorada do Google antes de publicar. Não inclua nota nem avaliações.</p>
    <pre class="evidence"><?= e('<script type="application/ld+json">' . "\n" . $data['schema_json'] . "\n" . '</script>') ?></pre>
<?php endif; ?>
