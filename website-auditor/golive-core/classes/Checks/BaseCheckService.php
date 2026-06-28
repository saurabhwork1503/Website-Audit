<?php



abstract class BaseCheckService
{
    public function __construct(protected HttpFetchService $fetcher) {}

    abstract public function run(): array;

    protected function pass(string $category, string $checkName, string $summary, array $extra = []): array
    {
        return array_merge([
            'category'   => $category,
            'check_name' => $checkName,
            'status'     => 'passed',
            'priority'   => 'medium',
            'summary'    => $summary,
            'details'    => '',
            'recommendation' => '',
            'raw_value'  => null,
        ], $extra);
    }

    protected function fail(string $category, string $checkName, string $summary, array $extra = []): array
    {
        return array_merge([
            'category'   => $category,
            'check_name' => $checkName,
            'status'     => 'failed',
            'priority'   => 'medium',
            'summary'    => $summary,
            'details'    => '',
            'recommendation' => '',
            'raw_value'  => null,
        ], $extra);
    }

    protected function warn(string $category, string $checkName, string $summary, array $extra = []): array
    {
        return array_merge([
            'category'   => $category,
            'check_name' => $checkName,
            'status'     => 'warning',
            'priority'   => 'medium',
            'summary'    => $summary,
            'details'    => '',
            'recommendation' => '',
            'raw_value'  => null,
        ], $extra);
    }

    protected function manual(string $category, string $checkName, string $summary, array $extra = []): array
    {
        return array_merge([
            'category'   => $category,
            'check_name' => $checkName,
            'status'     => 'manual',
            'priority'   => 'medium',
            'summary'    => $summary,
            'details'    => 'This check requires manual verification.',
            'recommendation' => 'Please review manually.',
            'raw_value'  => null,
        ], $extra);
    }
}
