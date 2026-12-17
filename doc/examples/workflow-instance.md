# Example: reading and voting on a workflow instance

A content object (node 123) is waiting for review in a workflow. The server runs with the profile `content` (or
`all`), the write gate is open and the acting user (the write account over stdio) has the policy `expworkflow/transition`. The names below
are placeholders.

1. Read the instances of the object:

```json
{"name": "exp_workflow_instance", "arguments": {"action": "status", "node_id": 123}}
```

The answer lists the instance (`instance`, `stage`, `modified`, `votes` per transition, `reviewers`). Note the
`instance` uuid, the `stage` and the `modified` value.

2. See what may be fired now, and what the history says:

```json
{"name": "exp_workflow_instance", "arguments": {"action": "transitions", "instance": "<uuid>"}}
{"name": "exp_workflow_instance", "arguments": {"action": "history", "instance": "<uuid>", "limit": 10}}
```

3. Fire or vote, with exactly what was read:

```json
{"name": "exp_workflow_instance_write", "arguments": {"action": "transition", "instance": "<uuid>",
 "transition": "approve", "stage": "review", "seen_modified": 1790000000, "comment": "Checked."}}
```

The answer is `outcome: fired` with the new stage, or `outcome: voted` with `votes` and `needed`. If the instance
changed since step 1, the call is refused with `outdated`: read the status again and repeat.

Over stdio all agents act as the one write account and count as one voter, so a transition that needs two different
people has to be voted on by people, not by two agents ([security.md](../security.md#workflow-instance-tools)).
