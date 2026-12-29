<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Apply the same checks to the file on the shared volume as to a report about to be published. */
final readonly class ReportReader
{
    public function __construct(private string $path)
    {
    }

    /**
     * Return null before the first publication. A present but invalid file must surface as an error.
     *
     * @return array<array-key,mixed>|null
     */
    public function read(): ?array
    {
        if (!is_file($this->path)) {
            return null;
        }

        $report = ReportFields::decode((string) file_get_contents($this->path));
        $this->validate($report->values);

        return $report->values;
    }

    /**
     * Bind the report to the active run when validating a new publication.
     *
     * @param array<array-key,mixed> $report
     */
    public function validate(array $report, ?string $expectedRunId = null): void
    {
        (new ReportedSuite(new ReportFields($report)))->validate($expectedRunId);
    }
}
