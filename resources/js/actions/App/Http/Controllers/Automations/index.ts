import AutomationCallController from './AutomationCallController'
import AutomationController from './AutomationController'

const Automations = {
    AutomationCallController: Object.assign(AutomationCallController, AutomationCallController),
    AutomationController: Object.assign(AutomationController, AutomationController),
}

export default Automations