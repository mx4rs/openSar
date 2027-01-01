# OpenSAR · Roadmap

**English** · [Русский](ROADMAP.ru.md) · [Українська](ROADMAP.uk.md) · [Қазақша](ROADMAP.kk.md)

[OpenSAR](README.md) · [Team testing guide](docs/TEAM-TESTING.md)

Our first priority is a handover that a small volunteer team can verify. The steps below describe what we plan to check. Future milestones are proposals without fixed dates.

| Stage | Status | What we want to verify |
| --- | --- | --- |
| [0.1.15](https://github.com/mx4rs/openSar/releases/tag/v0.1.15) · Training build | Available for testing | Install one ZIP, choose one of four languages and hand over a simulated search. |
| [0.2.0](https://github.com/mx4rs/openSar/pull/1) · Security and privacy | In review | Review the Security Center, session controls, retention and optional partial encryption. Test permissions, migration and recovery before release. |
| Next · Feedback from drills | Proposed | Turn recurring problems into reproducible issues. Link each fix to a test and invite the reporting team to retry. |
| Later · Unstable connections | Proposed | Simulate a lost response during group return. Show what was saved and retry safely without duplicates. |
| 1.0 · Operational readiness | No release date | Assess independent security review, backup restoration, concurrent edits and repeatable team trials. Document remaining risks before any recommendation for real use. |

[Automated checks](https://github.com/mx4rs/openSar/actions/workflows/ci.yml) cover a limited set of technical scenarios. [Test results](TESTING.md) distinguish those checks from human evaluation. A green build alone cannot establish operational readiness.

**Help set priorities.** [Describe a drill](https://github.com/mx4rs/openSar/issues/new?template=drill-en.yml) and tell us what made you stop or ask for help. Report security issues [privately](SECURITY.md).
