import Automations from './Automations'
import Home from './Home'
import InstallScriptController from './InstallScriptController'
import SharedFileController from './SharedFileController'
import AppEmbed from './AppEmbed'
import Desktop from './Desktop'
import Threads from './Threads'
import Deployments from './Deployments'
import PrReviews from './PrReviews'
import Auth from './Auth'
import WalkthroughController from './WalkthroughController'
import Tasks from './Tasks'
import TaskAttachmentController from './TaskAttachmentController'
import CostDashboardController from './CostDashboardController'
import UsageLimitsController from './UsageLimitsController'
import UsageCoverController from './UsageCoverController'
import AnalyticsController from './AnalyticsController'
import Repositories from './Repositories'
import Settings from './Settings'
import ObservationController from './ObservationController'
import ErrorFixController from './ErrorFixController'
import Ideas from './Ideas'
import YakUpdateController from './YakUpdateController'
import ChangelogController from './ChangelogController'
import HealthController from './HealthController'
import ServersController from './ServersController'
import RetryTemplateCopyController from './RetryTemplateCopyController'
import ServerSettingsController from './ServerSettingsController'
import DrainServerController from './DrainServerController'
import SystemController from './SystemController'
import ChannelController from './ChannelController'
import SkillController from './SkillController'
import MarketplaceController from './MarketplaceController'
import PromptController from './PromptController'
import PromptPreviewController from './PromptPreviewController'
import PromptVersionController from './PromptVersionController'
import PaletteSearchController from './PaletteSearchController'
import AskController from './AskController'
import AskPictureController from './AskPictureController'
import AskThreadController from './AskThreadController'
import Reviews from './Reviews'
import ReviewQuestionController from './ReviewQuestionController'
import ReviewAppController from './ReviewAppController'
import Projects from './Projects'
import Devices from './Devices'
import Cli from './Cli'
import Api from './Api'
import Internal from './Internal'
import ArtifactController from './ArtifactController'
import ReviewPillController from './ReviewPillController'
import VideoThemeAssetController from './VideoThemeAssetController'

const Controllers = {
    Automations: Object.assign(Automations, Automations),
    Home: Object.assign(Home, Home),
    InstallScriptController: Object.assign(InstallScriptController, InstallScriptController),
    SharedFileController: Object.assign(SharedFileController, SharedFileController),
    AppEmbed: Object.assign(AppEmbed, AppEmbed),
    Desktop: Object.assign(Desktop, Desktop),
    Threads: Object.assign(Threads, Threads),
    Deployments: Object.assign(Deployments, Deployments),
    PrReviews: Object.assign(PrReviews, PrReviews),
    Auth: Object.assign(Auth, Auth),
    WalkthroughController: Object.assign(WalkthroughController, WalkthroughController),
    Tasks: Object.assign(Tasks, Tasks),
    TaskAttachmentController: Object.assign(TaskAttachmentController, TaskAttachmentController),
    CostDashboardController: Object.assign(CostDashboardController, CostDashboardController),
    UsageLimitsController: Object.assign(UsageLimitsController, UsageLimitsController),
    UsageCoverController: Object.assign(UsageCoverController, UsageCoverController),
    AnalyticsController: Object.assign(AnalyticsController, AnalyticsController),
    Repositories: Object.assign(Repositories, Repositories),
    Settings: Object.assign(Settings, Settings),
    ObservationController: Object.assign(ObservationController, ObservationController),
    ErrorFixController: Object.assign(ErrorFixController, ErrorFixController),
    Ideas: Object.assign(Ideas, Ideas),
    YakUpdateController: Object.assign(YakUpdateController, YakUpdateController),
    ChangelogController: Object.assign(ChangelogController, ChangelogController),
    HealthController: Object.assign(HealthController, HealthController),
    ServersController: Object.assign(ServersController, ServersController),
    RetryTemplateCopyController: Object.assign(RetryTemplateCopyController, RetryTemplateCopyController),
    ServerSettingsController: Object.assign(ServerSettingsController, ServerSettingsController),
    DrainServerController: Object.assign(DrainServerController, DrainServerController),
    SystemController: Object.assign(SystemController, SystemController),
    ChannelController: Object.assign(ChannelController, ChannelController),
    SkillController: Object.assign(SkillController, SkillController),
    MarketplaceController: Object.assign(MarketplaceController, MarketplaceController),
    PromptController: Object.assign(PromptController, PromptController),
    PromptPreviewController: Object.assign(PromptPreviewController, PromptPreviewController),
    PromptVersionController: Object.assign(PromptVersionController, PromptVersionController),
    PaletteSearchController: Object.assign(PaletteSearchController, PaletteSearchController),
    AskController: Object.assign(AskController, AskController),
    AskPictureController: Object.assign(AskPictureController, AskPictureController),
    AskThreadController: Object.assign(AskThreadController, AskThreadController),
    Reviews: Object.assign(Reviews, Reviews),
    ReviewQuestionController: Object.assign(ReviewQuestionController, ReviewQuestionController),
    ReviewAppController: Object.assign(ReviewAppController, ReviewAppController),
    Projects: Object.assign(Projects, Projects),
    Devices: Object.assign(Devices, Devices),
    Cli: Object.assign(Cli, Cli),
    Api: Object.assign(Api, Api),
    Internal: Object.assign(Internal, Internal),
    ArtifactController: Object.assign(ArtifactController, ArtifactController),
    ReviewPillController: Object.assign(ReviewPillController, ReviewPillController),
    VideoThemeAssetController: Object.assign(VideoThemeAssetController, VideoThemeAssetController),
}

export default Controllers