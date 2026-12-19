import AutomationCallController from './AutomationCallController'
import AutomationListController from './AutomationListController'
import AutomationController from './AutomationController'
import BuiltInAutomationController from './BuiltInAutomationController'
import AutomationPageController from './AutomationPageController'
import AutomationMemoryController from './AutomationMemoryController'
import AutomationDraftController from './AutomationDraftController'
import AutomationAdoptController from './AutomationAdoptController'
import AutomationVersionController from './AutomationVersionController'
import AutomationEffectController from './AutomationEffectController'
import AutomationSuggestionController from './AutomationSuggestionController'
import AutomationSetupController from './AutomationSetupController'
import AutomationProposalController from './AutomationProposalController'
import AutomationResetController from './AutomationResetController'
import AutomationDuplicateController from './AutomationDuplicateController'
import AutomationDigestLinkController from './AutomationDigestLinkController'

const Automations = {
    AutomationCallController: Object.assign(AutomationCallController, AutomationCallController),
    AutomationListController: Object.assign(AutomationListController, AutomationListController),
    AutomationController: Object.assign(AutomationController, AutomationController),
    BuiltInAutomationController: Object.assign(BuiltInAutomationController, BuiltInAutomationController),
    AutomationPageController: Object.assign(AutomationPageController, AutomationPageController),
    AutomationMemoryController: Object.assign(AutomationMemoryController, AutomationMemoryController),
    AutomationDraftController: Object.assign(AutomationDraftController, AutomationDraftController),
    AutomationAdoptController: Object.assign(AutomationAdoptController, AutomationAdoptController),
    AutomationVersionController: Object.assign(AutomationVersionController, AutomationVersionController),
    AutomationEffectController: Object.assign(AutomationEffectController, AutomationEffectController),
    AutomationSuggestionController: Object.assign(AutomationSuggestionController, AutomationSuggestionController),
    AutomationSetupController: Object.assign(AutomationSetupController, AutomationSetupController),
    AutomationProposalController: Object.assign(AutomationProposalController, AutomationProposalController),
    AutomationResetController: Object.assign(AutomationResetController, AutomationResetController),
    AutomationDuplicateController: Object.assign(AutomationDuplicateController, AutomationDuplicateController),
    AutomationDigestLinkController: Object.assign(AutomationDigestLinkController, AutomationDigestLinkController),
}

export default Automations