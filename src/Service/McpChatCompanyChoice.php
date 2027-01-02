<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/** Only the authenticated customer's words can disambiguate companies. */
final class McpChatCompanyChoice
{
    public const ATTRIBUTE = 'mcp_app_company';
    public const QUESTION = 'Você tem acesso a mais de uma empresa. Qual delas deseja consultar? Informe apenas o nome da empresa.';

    public static function selected(string $body, array $companies): ?int
    {
        if (count($companies) === 1) {
            return (int) $companies[0]->getId();
        }
        if (preg_match('/\b(outra|outras|exceto|menos|diferente|não (?:é |a |da )?empresa|nao (?:e |a |da )?empresa)\b/iu', $body)) {
            return null;
        }
        $matches = [];
        foreach ($companies as $company) {
            foreach ([$company->getName(), $company->getAlias()] as $label) {
                $name = trim((string) $label);
                if ($name !== '' && preg_match('/(?<![\pL\pN])' . preg_quote($name, '/') . '(?![\pL\pN])/iu', $body)) {
                    $matches[(int) $company->getId()] = true;
                }
            }
        }

        return count($matches) === 1 ? array_key_first($matches) : null;
    }

    public static function needsChoice(string $body): bool
    {
        return (bool) preg_match('/\b(vendi|vendemos|faturei|faturamos|quanto|quantas?|total|valor|relatório|saldo|extrato|consultar|consulte|mostre)\b/iu', $body)
            && (bool) preg_match('/\b(vendi|vendemos|faturei|faturamos|vendas?|pix|faturamento|pedidos?|estoque|saldo|extrato|recebimentos?|pagamentos?|despesas?)\b/iu', $body);
    }
}
