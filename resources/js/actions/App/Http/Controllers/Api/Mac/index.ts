import MacReportController from './MacReportController'
import MacRunController from './MacRunController'

const Mac = {
    MacReportController: Object.assign(MacReportController, MacReportController),
    MacRunController: Object.assign(MacRunController, MacRunController),
}

export default Mac