# Security policy

## Reporting a vulnerability

Please open a private security advisory on GitHub or contact the maintainer
directly at lars@moelleken.org rather than filing a public issue if the
report includes vulnerability or exploit details.

## What this package does to stay safe by default

- **Deterministic Context Compilation**: Recall compilation produces reproducible
  briefings from bounded evidence.
- **Embedded Text Stays in Its Code Block**: Project documents, guidance directives,
  source excerpts and the required validation commands of the task and its hard
  constraints are rendered in a code fence longer than any run of backticks in them.
  Their text cannot close the fence and continue as a section of the briefing. Peer
  feedback is quoted line by line.
- **Path and File Isolation**: Task IDs and file references are strictly sanitized;
  generated recall bundles stay confined to designated output directories.
- **Contextual Exceptions**: No `@` error suppression; all errors throw
  typed exceptions without leaking credentials or environment secrets.

## What it does not do

- **It does not prevent prompt injection.** A model may still follow an instruction it
  reads inside a code block. The task text, `MEMORY.md`, LearningNotes, validated
  Findings, reasons and operating prompts are rendered as plain Markdown, without a fence. Select only
  sources you trust, and do not treat a compiled briefing as checked content.
- **`compile` does not scan for secrets.** A secret in a selected source ends up in
  `system.md`, `facts.json` or `recall.bundle.json`. Only the events that `log-outcome`
  writes to the history are checked for secret-like text.

## Supported versions

This project is pre-1.0; only the latest commit on the default branch
receives security fixes until a 1.0.0 stability policy is published.
