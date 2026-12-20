// Turns every held step into one `held` line. A step is held when the auto mode classifier escalates it
// (canUseTool) or denies it (a permission_denied system message); one tool_use_id never writes twice.
export function createHoldTracker(write) {
  const inputs = new Map();
  const reported = new Set();

  const report = ({ toolUseId, toolName, input, reasonType, reason, approvable, agentId }) => {
    if (toolUseId) {
      if (reported.has(toolUseId)) return;
      reported.add(toolUseId);
    }
    write({
      type: 'runner', event: 'held', toolUseId: toolUseId ?? null, toolName, input: input ?? {},
      reasonType: reasonType ?? null, reason: reason ?? null, approvable: approvable ?? null, agentId: agentId ?? null,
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
        reasonType: message.decision_reason_type, reason: message.decision_reason, agentId: message.agent_id,
      });
    },
    // The SDK's canUseTool options name the reason type and approvability in camelCase or snake_case depending on the CLI.
    escalated(toolName, input, options = {}) {
      report({
        toolUseId: options.toolUseID, toolName, input,
        reasonType: options.decisionReasonType ?? options.decision_reason_type,
        reason: options.decisionReason ?? options.decision_reason,
        approvable: options.classifierApprovable ?? options.classifier_approvable,
        agentId: options.agentID,
      });
    },
  };
}
