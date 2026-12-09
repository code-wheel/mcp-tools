# What stays stable

An assistant, a script or a saved prompt that calls MCP Tools depends on
its tools: their names, their inputs, and what they answer. This page says
what holds, and how that is checked on every release.

## The tool contract

[`tool-contract.json`](tool-contract.json) lists every tool of MCP Tools
and its submodules with what a client builds on:

- the tool's name;
- its inputs: name, type, whether it is required, the values it takes;
- its outputs: name and type;
- whether it only reads, and whether it asks before it runs.

Labels, descriptions and examples are not part of it. They improve when a
model is found to trip on them.

## What a release may change

Allowed in any release:

- new tools;
- new optional inputs, and inputs that become optional;
- more allowed values for an input;
- new outputs;
- a tool that asks before it runs where it did not;
- better descriptions and messages.

A break: a tool removed or renamed; an input removed, newly required or
narrowed (type, allowed values); a new required input; an output removed
or given a new type; a tool that only read and now writes.

- **From 1.0.0 on**, no break within a major version (1.x). A tool or
  input that has to go is deprecated first: it keeps working, says so in
  its description, and goes in the next major version.
- **Before 1.0.0** (the betas), a break is allowed, and the CHANGELOG names
  each one under "Breaking".

## How it is checked

Before every release, the contract is printed from the code on a site with
every submodule on, and compared with `tool-contract.json` (a change shows
as a diff of that file) and with the contract of the last release. A break
that is not allowed stops the release. The release checks are in the
development repository; the contract file is here, so anyone can compare
two releases.
