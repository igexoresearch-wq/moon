# Moon Program — repository development rules

## Mandatory reliability integration for new hardware

Existing reliability coverage is accepted as the current baseline. Do not launch a broad retrofit of legacy instruments or components solely to satisfy this rule. Preserve existing functionality and cockpit appearance.

**Every newly introduced simulated physical spacecraft component must be integrated with the existing reliability system as part of the same implementation.** This includes hardware modeled in the CSM, SM, LM, and other spacecraft where applicable.

Definition of done for any new component:
1. Register a stable, unique `component_key` and component ID in `reliability_components` via repeatable, non-destructive installation or migration code. Preserve existing mission states during upgrades; never reseed or overwrite existing component IDs.
2. Participate in the existing **single random roll per simulated second** produced by `moonReliabilityTick` in `reliability.php`. Keep the current ID-mapped six failure outcomes: one permanent and five temporary. Do not introduce an independent random failure roll in a new instrument or replace the shared mechanism.
3. Make state actually affect hardware behavior. State 1 is operational; 2 temporarily failed; 3 permanently failed; 4 deliberately off. A nonoperational actuator must not produce thrust or execute commands; a nonoperational sensor must not yield fresh valid measurements. Related features must safely handle loss of the hardware.
4. Apply failure status at the correct operation boundary: check hardware state before enabling an actuation or publishing a new measurement. Never rely solely on a warning lamp or a display cosmetic change.
5. Report failures through the existing reliability failure and alarm infrastructure, avoiding duplicate failure events or secret repairs. Temporary failures use the existing recovery rule; permanent failures persist until an explicit mission reset or authorized repair mechanic (if one is later implemented).
6. Check the power and dependency model if the new hardware consumes power or depends on other systems. A failed upstream component must not leave a downstream operation incorrectly available.
7. Add code-level tests for a working component, temporary failure, permanent failure, switched-off state, and recovery where applicable. Review failure behavior without requiring live GoDaddy deployment to mark implementation complete.
8. Document each new hardware key and its exact operational consequence. If a feature is purely a UI view of existing physical hardware, reuse that hardware's reliability state rather than creating an arbitrary independent failure.

A new feature is not implementation-complete until these checks are addressed. Exception: purely mathematical helpers, graphical views, and database records that do not represent distinct simulated physical hardware need not be registered individually.

## Completion and deployment
Mark checklist work complete when its production-intended repository implementation and code review are done; separately disclose that live runtime validation has not occurred. Do not reset active mission state or run destructive schema migrations just to add reliability coverage.
