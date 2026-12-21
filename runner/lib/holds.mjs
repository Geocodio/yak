// Turns every held step into one `held` line. A step is held when the auto mode classifier escalates it
// (canUseTool) or denies it (a permission_denied system message); one tool_use_id never writes twice.
// reasonType 'safetyCheck' is a step a person may allow only once, 'rule' a deny rule nobody can answer, anything
// else a normal hold.
export function createHoldTracker(write) {
  const inputs = new Map();
  const reported = new Set();

  const report = ({ toolUseId, toolName, input, reasonType, reason, agentId }) => {
    if (toolUseId) {
      if (reported.has(toolUseId)) return;
      reported.add(toolUseId);
    }
    write({
      type: 'runner', event: 'held', toolUseId: toolUseId ?? null, toolName, input: input ?? {},
      reasonType: reasonType ?? null, reason: reason ?? null, agentId: agentId ?? null,
    });
  };

  return {
    track(message) {
      if (message?.type !== 'assistant') return;
      const blocks = Array.isArray(message.message?.content) ? message.message.content : [];
      for (const block of blocks) if (block?.type === 'tool_use' && block.id) inputs.set(block.id, block.input ?? {});
    },
    denied(message) {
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
