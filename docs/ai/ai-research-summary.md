# AI Research Summary

Project: AI Tuition Platform
Tasks: AIT-005, AIT-006, AIT-007, AIT-008
Date: 2026-12-14
Status: Preliminary prototype validated

## 1. Research Objectives

- Sinhala handwritten answer recognition
- Semantic answer evaluation
- Full, partial and incorrect marking
- Independent AI verification
- Automatic correction
- Multi-page PDF recognition
- API failure recovery
- Preliminary cost analysis

## 2. Selected AI Models

Primary: gemini-3.5-flash-lite
Verification: gemini-3.1-flash-lite
Advanced correction: gemini-3.5-flash

Model selection remains subject to production testing.

## 3. Automated Test Results

Verification: 10/10
Correction: 10/10
Retry executor: 8/8
AI retry policy: 19/19
Pipeline integration: 7/7
Rubric integrity: 9/9
Rubric pipeline: 5/5

Total: 68/68 passed.

## 4. Multi-page PDF Experiment

Model: gemini-3.5-flash-lite
PDF size: 107380 bytes
Expected pages: 2
Recognized pages: 2
Expected answer entries: 10
Recognized answer entries: 10
Processing duration: 3.244 seconds
Input tokens: 1361
Output tokens: 686
Total tokens: 2047

Page structure validation: Passed.

The test document contains two different answer sets
with duplicate question numbers.

This test validates document extraction structure,
not marking accuracy.

## 5. AI Marking Architecture

- Authoritative tutor-approved marking rubric
- Structured AI responses
- Backend response validation
- Allowed marks validation
- Independent verification
- Advanced correction on disagreement
- Tutor review for unresolved answers
- Publication blocked until validated

## 6. Failure Handling

- Typed API exceptions
- Maximum three attempts per evaluation stage
- Exponential retry backoff
- Permanent failure detection
- Recoverable advanced correction failures
- Preservation of successful evaluations in memory

Persistent recovery will be implemented in Laravel.

## 7. Expected Monthly Workload

Students: 170
Papers per student: 8
Total papers: 1360
Total pages: 2720

Primary requests: 1360
Verification requests: 1360
Assumed advanced correction requests: 136

Estimated requests: 2856 before retries.

The advanced correction rate is an assumption.

## 8. Production PDF Strategy

Direct PDF processing with page-aware prompts
will be the primary approach.

Backend page counting and coverage validation
must be implemented.

Individual page rendering will be the fallback
when document processing is incomplete.

## 9. Known Limitations

- Sinhala handwriting transcription errors
- Overconfident readability classification
- Correlated errors between Gemini models
- AI-generated explanations not independently validated
- Successful live advanced correction outstanding
- Controlled multi-page marking test outstanding
- Representative tutor-marked accuracy testing pending
- Production budget enforcement pending
- Persistent evaluation auditing pending
- Automatic queue resumption pending

## 10. Conclusion

The preliminary prototype demonstrates the technical
feasibility of AI-assisted Sinhala answer evaluation.

Production accuracy has not been established.

Further representative testing and tutor acceptance
are required before automatic result publication.

The project may proceed to system architecture
and application development while these validation
activities continue.
