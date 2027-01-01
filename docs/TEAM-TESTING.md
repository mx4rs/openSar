# OpenSAR · Team testing guide

**English** · [Русский](TEAM-TESTING.ru.md) · [Українська](TEAM-TESTING.uk.md) · [Қазақша](TEAM-TESTING.kk.md)

[OpenSAR](../README.md) · [Roadmap](../ROADMAP.md)

> [!WARNING]
> Use only invented records on an isolated test site. Keep drills separate from real operations. Do not enter real names, locations, phone numbers, images or medical details.

## Two people, one handover

Allow about 20 minutes after setup. One person starts as coordinator and the other takes over. A laptop and a phone are useful. You can also try both roles yourself with separate accounts. Say which approach you used.

1. **Set up.** Follow the [installation guide](../README.md). An OpenSAR administrator prepares the exercise on the test site. A separate coordinator account needs access to the same search for the handover. Record the version, device and language. If someone prepared the site, mark installation as untested.
2. **Prepare the exercise.** Create a fictional report and open a search. Register four fictional volunteers and form Alpha and Bravo, each with a leader. Create tasks North, Lake and Gate. Assign North to Alpha and Lake to Bravo. Leave Gate unassigned. Record only Alpha’s departure.
3. **Hand over.** Give the second coordinator the search number only. Ask which group is still out, which has an assignment but has not left and which task is unassigned. Note the time and any hints needed.
4. **Close the loop.** Announce a simulated return. Have the second coordinator record it on a phone. Reload the search on the first device and check the group history together.

<details>
<summary>Expected outcome for the facilitator</summary>

Alpha was out, Bravo was assigned and Gate was unassigned. After the exercise, Alpha has one recorded return, Bravo has no departure and Gate is still unassigned. Record any difference, including an action that was unavailable for the selected role. Do not grant administrator privileges just to finish a test.

</details>

## Report and retest

Share one observation per public report. Describe the steps, expected and actual result, and whether you needed help. A failed trial is useful. Leave out personal data, organization names, live URLs, screen recordings and logs. Send security concerns [privately](../SECURITY.md). Remove test access and records from the isolated site when finished.

When a fix is available, repeat the same steps and add the version and outcome to the original issue. Reports do not imply endorsement. We will ask permission before quoting participants or identifying a team.

**[Report a team drill](https://github.com/mx4rs/openSar/issues/new?template=drill-en.yml)**
