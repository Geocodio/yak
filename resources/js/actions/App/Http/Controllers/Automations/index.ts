import AutomationCallController from './AutomationCallController'
import AutomationController from './AutomationController'
import BuiltInAutomationController from './BuiltInAutomationController'

const Automations = {
    AutomationCallController: Object.assign(AutomationCallController, AutomationCallController),
    AutomationController: Object.assign(AutomationController, AutomationController),
    BuiltInAutomationController: Object.assign(BuiltInAutomationController, BuiltInAutomationController),
}

export default Automations