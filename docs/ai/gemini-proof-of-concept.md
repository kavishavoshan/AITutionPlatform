# Gemini API Proof of Concept

## Document Information

- Task: AIT-004
- Version: 1.0
- Date: 2026-12-14
- Status: Initial proof of concept passed

## Objectives

- Verify Gemini API authentication.
- Identify available AI models.
- Validate Sinhala language processing.
- Validate semantic answer evaluation.
- Validate structured JSON responses.
- Measure token usage and response time.

## Implementation

- PHP 8.5.12
- Native PHP cURL
- Gemini REST API
- Environment-based API credentials
- Reusable GeminiClient class

## Test Case SINHALA-001

Model answer: පරිසර හිතකාමී

Student answer: සොබාදහමට හිතකර

Expected classification: correct

Expected marks: 2/2

## Test Results

| Metric | Gemini 3.1 Flash-Lite | Gemini 3.5 Flash-Lite |
|---|---|---|
| HTTP Status | 200 | 200 |
| Duration | 3.560 seconds | 1.468 seconds |
| Input tokens | 253 | 253 |
| Output tokens | 147 | 185 |
| Total tokens | 400 | 438 |
| Awarded marks | 2/2 | 2/2 |
| Semantic match | True | True |
| Finish reason | STOP | STOP |
| Result | PASS | PASS |

## Findings

Both models correctly recognized semantically
equivalent Sinhala answers.

Both models returned valid JSON responses
and correct marks with Sinhala feedback.

Gemini 3.5 Flash-Lite demonstrated lower
latency in this individual test.

## Preliminary Model Selection

Primary candidate: gemini-3.5-flash-lite

Alternative candidate: gemini-3.1-flash-lite

Production model selection remains subject
to handwriting accuracy, marking accuracy,
verification reliability and cost analysis.

## Security

API credentials are supplied through
environment variables.

Private examination papers and AI outputs
must not be committed to Git.

## Limitations

Only one synthetic text-based marking case
has been tested.

Handwriting recognition, PDF processing,
partial marking and independent verification
remain unvalidated.

## Next Steps

- AIT-005: Sinhala handwriting recognition
- AIT-006: Semantic marking test suite
- AIT-007: Independent AI verification
- AIT-008: Accuracy and cost analysis
