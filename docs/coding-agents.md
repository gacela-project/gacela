# Coding agents

A coding agent working in your project knows PHP in general, not Gacela. Left alone, it imports another module's classes directly, builds services with `new` outside the Factory, and never runs the checks that would catch either. Gacela ships a short guide that teaches it the module rules and the commands that verify them.

## Point your agent at the guide

```bash
vendor/bin/gacela agents:install
```

This writes a block into the project's `AGENTS.md`, creating the file if there is none:

```markdown
<!-- gacela:start -->
## Gacela

This project is split into Gacela modules. Before changing PHP code, read `vendor/gacela-project/gacela/resources/agents/gacela.md` and follow it. Check your work with `vendor/bin/gacela doctor --only-problems`. (Written by `vendor/bin/gacela agents:install`.)
<!-- gacela:end -->
```

- **A pointer, not a copy.** The guide lives in the installed package, so it always describes the version you run, and upgrading Gacela updates it with nothing to regenerate.
- **Safe to run again.** Only the text between the markers is ever rewritten. Everything else in `AGENTS.md` is yours and is left exactly as it was.
- **Most agents read `AGENTS.md`.** Claude Code does too, unless the project has a `CLAUDE.md`, `.claude/CLAUDE.md` or `CLAUDE.local.md`: then it reads those instead. The command adds the block to each of them that exists, except to one that imports `AGENTS.md`, and never creates one. When it reads a `CLAUDE.md` above the project instead, give the project its own and run the command again. An older Claude Code reads no `AGENTS.md`: put a line `@AGENTS.md` into a `CLAUDE.md` beside it.

## What the guide covers

[`resources/agents/gacela.md`](../resources/agents/gacela.md) is under 150 lines, short enough to sit in an agent's context next to your own rules:

- the four pillars and how they are found by name;
- the rules: cross a module only through its Facade, Facades delegate, Factories build, Providers supply other modules;
- which way to get a dependency, pointing at [getting a dependency](getting-a-dependency.md);
- the commands that answer "is this right?" in one call: `doctor --only-problems`, `debug:graph --check`, `debug:graph App/Billing`, `debug:module`;
- that none of these commands checks the rule about Facades, and the two static analysis rules that do;
- testing a module with `bootstrapModule()`.

It points at the docs in `vendor/gacela-project/gacela/docs/` for anything deeper, so an agent reads the page for the version you have installed.
