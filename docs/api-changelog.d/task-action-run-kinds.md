#### Runs of task actions name the task (2027-01-02)

`POST tasks/{task}/retry` and `POST tasks/{task}/rerun-review` on a task that is not the latest of its thread now answer with a run whose `kind` names the task: `task.retry:t{taskId}` and `task.rerun-review:t{taskId}`. Before, such a request joined the pending run of another task of the thread and did nothing. The latest task of a thread, and a task without a thread, keep the plain kind. Match the part before the first `:` when you only need the action.

`GET action-runs/{id}` now also answers the run of a task without a thread to anyone who may view that task, not only to the person who started it. The protocol stays 1.
