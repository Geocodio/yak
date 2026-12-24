import RepositoryAccessCheckController from './RepositoryAccessCheckController'
import RepositoryController from './RepositoryController'
import BulkRepositoryController from './BulkRepositoryController'
import GitHubRepoSearchController from './GitHubRepoSearchController'
import GitHubAccountsCheckController from './GitHubAccountsCheckController'
import GitHubCiDetectController from './GitHubCiDetectController'
import RepositoryDatasetController from './RepositoryDatasetController'
import SentryAlertController from './SentryAlertController'
import RepositoryActionController from './RepositoryActionController'
import ApprovalSettingsController from './ApprovalSettingsController'
import RepositoryRunController from './RepositoryRunController'
import RepositorySettingsController from './RepositorySettingsController'
import ManifestController from './ManifestController'
import RepositoryAutomationBudgetController from './RepositoryAutomationBudgetController'
import RepositoryClaudeAccountController from './RepositoryClaudeAccountController'

const Repositories = {
    RepositoryAccessCheckController: Object.assign(RepositoryAccessCheckController, RepositoryAccessCheckController),
    RepositoryController: Object.assign(RepositoryController, RepositoryController),
    BulkRepositoryController: Object.assign(BulkRepositoryController, BulkRepositoryController),
    GitHubRepoSearchController: Object.assign(GitHubRepoSearchController, GitHubRepoSearchController),
    GitHubAccountsCheckController: Object.assign(GitHubAccountsCheckController, GitHubAccountsCheckController),
    GitHubCiDetectController: Object.assign(GitHubCiDetectController, GitHubCiDetectController),
    RepositoryDatasetController: Object.assign(RepositoryDatasetController, RepositoryDatasetController),
    SentryAlertController: Object.assign(SentryAlertController, SentryAlertController),
    RepositoryActionController: Object.assign(RepositoryActionController, RepositoryActionController),
    ApprovalSettingsController: Object.assign(ApprovalSettingsController, ApprovalSettingsController),
    RepositoryRunController: Object.assign(RepositoryRunController, RepositoryRunController),
    RepositorySettingsController: Object.assign(RepositorySettingsController, RepositorySettingsController),
    ManifestController: Object.assign(ManifestController, ManifestController),
    RepositoryAutomationBudgetController: Object.assign(RepositoryAutomationBudgetController, RepositoryAutomationBudgetController),
    RepositoryClaudeAccountController: Object.assign(RepositoryClaudeAccountController, RepositoryClaudeAccountController),
}

export default Repositories