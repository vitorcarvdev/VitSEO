<?php
use VitSeo\Support\OfficialData;

$o = $officialValue ?? OfficialData::fromInput([]);
$shown = [
    'cnpj' => $o['cnpj'] !== '' ? OfficialData::formatCnpj($o['cnpj']) : '',
    'cep' => $o['cep'] !== '' ? OfficialData::formatCep($o['cep']) : '',
    'whatsapp' => $o['whatsapp'] !== '' ? OfficialData::formatPhone($o['whatsapp']) : '',
    'phone' => $o['phone'] !== '' ? OfficialData::formatPhone($o['phone']) : '',
    'years' => $o['years'] > 0 ? (string) $o['years'] : '',
    'same_as' => implode("\n", $o['same_as']),
];
$value = static fn (string $key): string => (string) ($shown[$key] ?? $o[$key] ?? '');

/** Campo de texto com rótulo acima, dica opcional e largura total da célula. */
$text = static function (string $key, string $label, string $placeholder, int $max, string $hint = '', string $class = '') use ($value): void {
    $id = 'official-' . $key;
    echo '<div class="field' . ($class !== '' ? ' ' . e($class) : '') . '">';
    echo '<label for="' . e($id) . '">' . e($label) . '</label>';
    echo '<input id="' . e($id) . '" type="text" name="official[' . e($key) . ']" maxlength="' . $max . '" value="' . e($value($key)) . '" placeholder="' . e($placeholder) . '" autocomplete="off">';
    if ($hint !== '') {
        echo '<p class="hint">' . e($hint) . '</p>';
    }
    echo '</div>';
};
?>
<main class="home" id="conteudo">
    <div class="wrap home-wrap">
        <p class="wordmark"><span class="mark" aria-hidden="true"></span> VitSEO</p>
        <p class="eyebrow">Auditoria SEO baseada em evidências</p>
        <h1>Analise um site</h1>
        <p class="lede">Auditoria técnica, SEO e semântica baseada em evidências reais.</p>

        <?php if (!empty($error)): ?>
            <div class="alert" role="alert">
                <strong><?= e($error['title']) ?></strong>
                <p><?= e($error['message']) ?></p>
            </div>
        <?php endif; ?>

        <form class="audit-form" id="audit-form" method="post" action="">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">

            <section class="card stack" aria-label="Site a analisar">
                <div class="grid grid--top">
                    <div class="field">
                        <label for="url">URL do site</label>
                        <input id="url" name="url" type="text" inputmode="url" spellcheck="false" maxlength="2000" placeholder="https://exemplo.com.br/" value="<?= e($urlValue ?? '') ?>" required>
                    </div>
                    <div class="field">
                        <label for="keyword">Palavra-chave principal <span class="opt">opcional</span></label>
                        <input id="keyword" name="keyword" type="text" spellcheck="false" maxlength="120" placeholder="Ex.: serviço + cidade" value="<?= e($keywordValue ?? '') ?>" autocomplete="off">
                    </div>
                </div>
                <p class="hint">Com a palavra-chave, o VitSEO confere se ela aparece no title, na description, no H1, nos textos e nos alt das imagens.</p>
            </section>

            <details class="card official"<?= !OfficialData::isEmpty($o) ? ' open' : '' ?>>
                <summary>Dados oficiais do negócio <span class="opt">opcional</span></summary>
                <p class="hint">Compara com o que o site publica e monta o JSON-LD de negócio local. Preencha só o que quiser conferir.</p>

                <fieldset class="group">
                    <legend>Identificação</legend>
                    <div class="grid">
                        <?php $text('name', 'Nome', 'Nome da empresa', 100); ?>
                        <?php $text('legal_name', 'Razão social', 'Razão social', 120); ?>
                        <?php $text('cnpj', 'CNPJ', '00.000.000/0000-00', 30); ?>
                        <?php $text('registro', 'Registro profissional', 'Número do registro', 60, 'CRC, CRM, OAB, CREA…'); ?>
                    </div>
                </fieldset>

                <fieldset class="group">
                    <legend>Endereço</legend>
                    <div class="stack">
                        <?php $text('street', 'Rua, número e bairro', 'Rua, número e bairro', 150); ?>
                        <div class="grid grid--addr">
                            <?php $text('city', 'Cidade', 'Cidade', 80); ?>
                            <?php $text('state', 'UF', 'UF', 2); ?>
                            <?php $text('cep', 'CEP', '00000-000', 12); ?>
                        </div>
                    </div>
                </fieldset>

                <fieldset class="group">
                    <legend>Contato e atendimento</legend>
                    <div class="grid">
                        <?php $text('whatsapp', 'WhatsApp (contato principal)', '(00) 00000-0000', 30); ?>
                        <?php $text('phone', 'Telefone fixo', '(00) 0000-0000', 30); ?>
                        <?php $text('hours', 'Horário de atendimento', 'Dias e horários de atendimento', 200, 'Escreva como no Perfil da Empresa no Google.', 'span-2'); ?>
                        <?php $text('years', 'Anos de atuação', 'Somente o número', 3); ?>
                    </div>
                </fieldset>

                <fieldset class="group">
                    <legend>Dados estruturados</legend>
                    <div class="grid">
                        <div class="field">
                            <label for="official-schema_type">Tipo de negócio (JSON-LD)</label>
                            <select id="official-schema_type" name="official[schema_type]">
                                <?php foreach (OfficialData::SCHEMA_TYPES as $type => $label): ?>
                                    <option value="<?= e($type) ?>"<?= $o['schema_type'] === $type ? ' selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field span-2">
                            <label for="official-same_as">Redes sociais oficiais</label>
                            <textarea id="official-same_as" name="official[same_as]" rows="3" maxlength="1200" placeholder="Um link por linha"><?= e($value('same_as')) ?></textarea>
                            <p class="hint">Instagram, Facebook, YouTube e outros perfis do negócio.</p>
                        </div>
                    </div>
                </fieldset>
            </details>

            <section class="card checks" aria-label="Opções da análise">
                <label class="option">
                    <input type="checkbox" name="pagespeed" value="1" <?= ($pagespeedValue ?? true) ? 'checked' : '' ?>>
                    <span><strong>Medir velocidade no celular</strong><small>PageSpeed Insights, do Google. Acrescenta de 20 a 60 segundos.</small></span>
                </label>
                <label class="option">
                    <input type="checkbox" name="crawl" value="1" <?= ($crawlValue ?? true) ? 'checked' : '' ?>>
                    <span><strong>Varrer o site pelo sitemap</strong><small>Analisa até 60 páginas e o blog. Acrescenta de 20 a 90 segundos.</small></span>
                </label>
            </section>

            <button type="submit" class="submit">Analisar site</button>
        </form>
        <p class="fine">Nenhum dado da análise é armazenado.</p>
    </div>
</main>
