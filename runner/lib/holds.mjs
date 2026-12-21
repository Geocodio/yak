import { asWritten } from './options.mjs';

// Turns every held step into one `held` line. A step is held when the auto mode classifier escalates it
// (canUseTool) or denies it (a permission_denied system message); one tool_use_id never writes twice.
// reasonType 'safetyCheck' is a step a person may allow only once, 'rule' a deny rule nobody can answer, anything
// else a normal hold.
export function createHoldTracker(write) {
  const inputs = new Map();
  const reported = new Set();
  const excused = new Set();

  const report = ({ toolUseId, toolName, input, reasonType, reason, agentId }) => {
    if (toolUseId) {
      if (reported.has(toolUseId)) return;
      reported.add(toolUseId);
    }
    write({
      type: 'runner', event: 'held', toolUseId: toolUseId ?? null, toolName, input: asWritten(input) ?? {},
      reasonType: reasonType ?? null, reason: reason ?? null, agentId: agentId ?? null,
    });
  };

  return {
    track(message) {
      if (message?.type !== 'assistant') return;
      const blocks = Array.isArray(message.message?.content) ? message.message.content : [];
      for (const block of blocks) if (block?.type === 'tool_use' && block.id) inputs.set(block.id, block.input ?? {});
    },
    // A call the runner refused on purpose without holding it (a tool that is not offered in threads).
    excuse(toolUseId) {
      if (toolUseId) excused.add(toolUseId);
    },
    // The turn's result lists every refused call. One that never wrote a held line (a refusal whose permission_denied
    // message did not come) is shown as a closed step, so no refusal goes unseen. A question is no step.
    reconcile(result) {
      const denials = Array.isArray(result?.permission_denials) ? result.permission_denials : [];
      for (const denial of denials) {
        const toolUseId = denial?.tool_use_id;
        if (!toolUseId || reported.has(toolUseId) || excused.has(toolUseId) || denial.tool_name === 'AskUserQuestion') continue;
        report({ toolUseId, toolName: denial.tool_name ?? 'unknown', input: denial.tool_input ?? inputs.get(toolUseId), reasonType: 'rule', reason: null, agentId: null });
      }
    },
    denied(message) {
      if (excused.has(message.tool_use_id)) return;
      report({
        toolUseId: message.tool_use_id, toolName: message.tool_name, input: inputs.get(message.tool_use_id),
        reasonType: message.decision_reason_type, reason: message.decision_reason ?? message.message, agentId: message.agent_id,
      });
    },
    // The SDK marks a call its safety check could not judge, or one a stray click must not approve. A reason type is
    // read too in case a CLI sends one; only a safety check is taken from it.
    escalated(toolName, input, options = {}) {
      const namedType = options.decisionReasonType ?? options.decision_reason_type;
      const isSafetyCheck = options.autoModeUnchecked === true || options.defaultToNo === true || namedType === 'safetyCheck';
      report({
        toolUseId: options.toolUseID, toolName, input,
        reasonType: isSafetyCheck ? 'safetyCheck' : null,
        reason: options.decisionReason ?? options.decision_reason,
        agentId: options.agentID,
      });
    },
  };
}
