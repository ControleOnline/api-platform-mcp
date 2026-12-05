<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;

/**
 * Smart triage (ControleOnline/app-community#1813): the company's AI reads the customer's message and picks the
 * department, so the department menu is only sent when the message does not make it clear. Any failure (no AI,
 * provider error, unclear answer) returns null and the menu is used, as before.
 */
class McpConversationClassifier implements ConversationClassifierInterface
{
    private const SYSTEM = 'Você faz a triagem da mensagem de um cliente que chegou pelo WhatsApp ou e-mail de uma empresa. '
        . 'Escolha o departamento que deve atender, entre as opções dadas, SOMENTE quando a mensagem deixar o assunto claro. '
        . 'Saudações e mensagens vagas ou ambíguas ("oi", "bom dia", "preciso de ajuda", "tenho uma dúvida") não são claras. '
        . 'Responda SOMENTE com a chave do departamento, ou unknown.';
    private const DESCRIPTIONS = [
        'support' => 'Suporte: problemas, erros, dúvidas de uso, acesso, pedidos e cobranças de quem já é cliente',
        'relationship' => 'Comercial: preços, planos, orçamentos, compras, contratação e novos negócios',
    ];

    public function __construct(
        private readonly McpChatProviderConfig $providers,
        private readonly McpChatLlmClient $llm,
    ) {
    }

    /** @param list<string> $contexts */
    public function classify(People $company, string $message, array $contexts): ?string
    {
        $message = trim(mb_substr($message, 0, 2000));
        if ($message === '' || count($contexts) < 2) {
            return null;
        }
        try {
            $candidates = $this->providers->candidates($company, null);
            if ($candidates === []) {
                return null;
            }
            [$provider, $config] = $candidates[0];
            $answer = $this->llm->run($provider, $config, self::SYSTEM,
                [['role' => 'user', 'content' => self::prompt($message, $contexts)]], [],
                static fn () => throw new \LogicException('No tools in the triage.'));
        } catch (\Throwable) {
            return null;
        }

        return self::parse((string) $answer, $contexts);
    }

    /** @param list<string> $contexts */
    public static function prompt(string $message, array $contexts): string
    {
        $options = array_map(static fn (string $key): string => "- {$key}: " . (self::DESCRIPTIONS[$key] ?? $key), $contexts);

        return "Departamentos:\n" . implode("\n", $options) . "\n\nMensagem do cliente:\n" . $message;
    }

    /** @param list<string> $contexts */
    public static function parse(string $answer, array $contexts): ?string
    {
        $key = strtolower(trim($answer, " \t\n\r\0\x0B\"'`.*"));

        return in_array($key, $contexts, true) ? $key : null;
    }
}
