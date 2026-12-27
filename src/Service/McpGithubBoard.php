<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Puts an issue opened by the AI on the GitHub Project 1 "Controle Online" with Status = Backlog
 * (api-platform-mcp#170). The REST POST /issues does not add the issue to any board, so without this the task
 * stays invisible to the delivery pipeline (app-community#1873 and #1874).
 *
 * Uses GraphQL: read the project and its Status option, addProjectV2ItemById, then updateProjectV2ItemFieldValue.
 * Never throws: the issue is already created, so a board failure is returned as a reason for the AI to report.
 */
final class McpGithubBoard
{
    public const PROJECT_NUMBER = 1;
    public const PROJECT_TITLE = 'Controle Online';
    public const STATUS_FIELD = 'Status';
    public const STATUS = 'Backlog';

    private const PROJECT_QUERY = 'query($org: String!, $number: Int!, $field: String!) { organization(login: $org) { '
        . 'projectV2(number: $number) { id field(name: $field) { ... on ProjectV2SingleSelectField { id options { id name } } } } } }';
    private const ADD_ITEM = 'mutation($project: ID!, $content: ID!) { addProjectV2ItemById(input: '
        . '{projectId: $project, contentId: $content}) { item { id } } }';
    private const SET_STATUS = 'mutation($project: ID!, $item: ID!, $field: ID!, $option: String!) { updateProjectV2ItemFieldValue('
        . 'input: {projectId: $project, itemId: $item, fieldId: $field, value: {singleSelectOptionId: $option}}) { projectV2Item { id } } }';

    /** @var callable(string, string, array<string, mixed>): array{status: int, body: array<mixed>} */
    private $http;

    public function __construct(callable $http)
    {
        $this->http = $http;
    }

    /** @return string|null null when the issue is on the board in Backlog; otherwise why it is not. */
    public function addToBacklog(string $issueNodeId): ?string
    {
        if ($issueNodeId === '') {
            return 'GitHub did not return the issue id.';
        }
        try {
            $project = $this->graphql(self::PROJECT_QUERY, ['org' => McpGithubClient::ORG, 'number' => self::PROJECT_NUMBER, 'field' => self::STATUS_FIELD]);
            $projectId = (string) ($project['organization']['projectV2']['id'] ?? '');
            $field = $project['organization']['projectV2']['field'] ?? [];
            $option = self::option(is_array($field) ? (array) ($field['options'] ?? []) : []);
            if ($projectId === '' || empty($field['id']) || $option === null) {
                return 'project ' . self::PROJECT_NUMBER . ' or its ' . self::STATUS_FIELD . ' "' . self::STATUS . '" was not found.';
            }
            $added = $this->graphql(self::ADD_ITEM, ['project' => $projectId, 'content' => $issueNodeId]);
            $itemId = (string) ($added['addProjectV2ItemById']['item']['id'] ?? '');
            if ($itemId === '') {
                return 'GitHub did not add the issue to the project.';
            }
            $this->graphql(self::SET_STATUS, ['project' => $projectId, 'item' => $itemId, 'field' => (string) $field['id'], 'option' => $option]);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** @param array<mixed> $options */
    private static function option(array $options): ?string
    {
        foreach ($options as $option) {
            if (is_array($option) && strcasecmp(trim((string) ($option['name'] ?? '')), self::STATUS) === 0 && !empty($option['id'])) {
                return (string) $option['id'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<mixed>
     */
    private function graphql(string $query, array $variables): array
    {
        $response = ($this->http)('POST', '/graphql', ['query' => $query, 'variables' => $variables]);
        $errors = $response['body']['errors'] ?? null;
        if ($response['status'] !== 200 || !empty($errors)) {
            // Only GitHub's own error text is passed on; the request (and its token) never is.
            $message = is_array($errors) && isset($errors[0]['message']) ? ': ' . mb_substr((string) $errors[0]['message'], 0, 200) : '';
            throw new \RuntimeException('GitHub GraphQL failed (HTTP ' . $response['status'] . ')' . $message . '.');
        }

        return (array) ($response['body']['data'] ?? []);
    }
}
