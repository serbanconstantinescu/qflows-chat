# ProjectChat

A [qflows](https://example.com) plugin that adds **Chat** to the project menu: a conversation with the current project.

- **Chat with your data**: questions answered from the project's data tables, files, knowledge bases, variables and executions, and from the integrations and MCP servers the project can use. Rows come back as tables (CSV, or saved as a new data table); numbers as charts.
- **Build and change workflows** from a description: the chat reads the step types and the workflow's draft, then saves a new draft. A card shows the steps added, removed and changed, with *Open in designer* and *Revert*. It never publishes.
- **Ask / Agent modes**: Ask only reads. In Agent mode each call that changes something waits for *Run* or *Skip* (or runs at once with *Allow changes*, until the chat has read data or anything from outside in the same request).
- **@-mentions** point the chat at a table, workflow, knowledge base, file, execution or integration.

The chat works **as the person** using it (their role's permissions), on the account's **Assistant** (its provider, model and monthly budget, or the System AI's credits) with the Assistant's data access, and under the account's AI policy. Each message is answered by a daemon job; the page follows it live. Conversations are private to their person.

## Installation

The plugin lives in its own repository and is cloned into the core's `app/plugins/` folder (which the core's `.gitignore` ignores):

```sh
cd app/plugins
git clone <repository> ProjectChat
```

Then turn it on in `plugins.json` (next to `app.env`; see `plugins.json.example`) and create its index:

```sh
./v sys::indexes
```

## Checks

`app/v check::run --only=projectchat` (the core's check suite, hook `check:suites`).

## License

AGPL-3.0, as qflows.
