<?php

declare(strict_types=1);

namespace VitSeo\Analysis;

final class Finding
{
    public function __construct(
        public readonly string $title,
        public readonly string $severity,
        public readonly string $classification,
        public readonly string $evidence,
        public readonly string $explanation,
        public readonly ?string $recommendation = null,
        public readonly string $category = 'geral',
        /** false = não dá para corrigir no código do site (infra, conteúdo do negócio, observação). Não aparece no relatório nem no prompt. */
        public readonly bool $fixable = true,
        /** true = depende de decisão de design; a IA de desenvolvimento não deve aplicar sem autorização. */
        public readonly bool $layoutReview = false,
    ) {
    }
}
