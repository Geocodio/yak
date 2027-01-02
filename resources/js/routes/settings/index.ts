import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../wayfinder'
import digest from './digest'
import automations from './automations'
import github from './github'
import linearCc9558 from './linear'
import agentsMd840cd9 from './agents-md'
import writingStyle from './writing-style'
import lookCc2b06 from './look'
import notifications1ce82a from './notifications'
import threadList from './thread-list'
import linearTicketList from './linear-ticket-list'
import lists from './lists'
import video6ca361 from './video'
import claudeAccounts97a877 from './claude-accounts'
import devices95ecd0 from './devices'
import datasetLogins5af6a9 from './dataset-logins'
import limits826b1a from './limits'
import prReview3ef9f1 from './pr-review'
import people9bdfa7 from './people'
import onePassword52554d from './one-password'
import sshKeysBc2a90 from './ssh-keys'
/**
* @see \App\Http\Controllers\Settings\LinearConnectionController::linear
* @see app/Http/Controllers/Settings/LinearConnectionController.php:15
* @route '/settings/linear'
*/
export const linear = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: linear.url(options),
    method: 'get',
})

linear.definition = {
    methods: ["get","head"],
    url: '/settings/linear',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\LinearConnectionController::linear
* @see app/Http/Controllers/Settings/LinearConnectionController.php:15
* @route '/settings/linear'
*/
linear.url = (options?: RouteQueryOptions) => {
    return linear.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\LinearConnectionController::linear
* @see app/Http/Controllers/Settings/LinearConnectionController.php:15
* @route '/settings/linear'
*/
linear.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: linear.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\LinearConnectionController::linear
* @see app/Http/Controllers/Settings/LinearConnectionController.php:15
* @route '/settings/linear'
*/
linear.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: linear.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\AgentsMdController::agentsMd
* @see app/Http/Controllers/Settings/AgentsMdController.php:17
* @route '/settings/agents-md'
*/
export const agentsMd = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: agentsMd.url(options),
    method: 'get',
})

agentsMd.definition = {
    methods: ["get","head"],
    url: '/settings/agents-md',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\AgentsMdController::agentsMd
* @see app/Http/Controllers/Settings/AgentsMdController.php:17
* @route '/settings/agents-md'
*/
agentsMd.url = (options?: RouteQueryOptions) => {
    return agentsMd.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\AgentsMdController::agentsMd
* @see app/Http/Controllers/Settings/AgentsMdController.php:17
* @route '/settings/agents-md'
*/
agentsMd.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: agentsMd.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\AgentsMdController::agentsMd
* @see app/Http/Controllers/Settings/AgentsMdController.php:17
* @route '/settings/agents-md'
*/
agentsMd.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: agentsMd.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\LookController::look
* @see app/Http/Controllers/Settings/LookController.php:21
* @route '/settings/look'
*/
export const look = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: look.url(options),
    method: 'get',
})

look.definition = {
    methods: ["get","head"],
    url: '/settings/look',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\LookController::look
* @see app/Http/Controllers/Settings/LookController.php:21
* @route '/settings/look'
*/
look.url = (options?: RouteQueryOptions) => {
    return look.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\LookController::look
* @see app/Http/Controllers/Settings/LookController.php:21
* @route '/settings/look'
*/
look.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: look.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\LookController::look
* @see app/Http/Controllers/Settings/LookController.php:21
* @route '/settings/look'
*/
look.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: look.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\NotificationController::notifications
* @see app/Http/Controllers/Settings/NotificationController.php:16
* @route '/settings/notifications'
*/
export const notifications = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: notifications.url(options),
    method: 'get',
})

notifications.definition = {
    methods: ["get","head"],
    url: '/settings/notifications',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\NotificationController::notifications
* @see app/Http/Controllers/Settings/NotificationController.php:16
* @route '/settings/notifications'
*/
notifications.url = (options?: RouteQueryOptions) => {
    return notifications.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\NotificationController::notifications
* @see app/Http/Controllers/Settings/NotificationController.php:16
* @route '/settings/notifications'
*/
notifications.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: notifications.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\NotificationController::notifications
* @see app/Http/Controllers/Settings/NotificationController.php:16
* @route '/settings/notifications'
*/
notifications.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: notifications.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\VideoThemeController::video
* @see app/Http/Controllers/Settings/VideoThemeController.php:21
* @route '/settings/video'
*/
export const video = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: video.url(options),
    method: 'get',
})

video.definition = {
    methods: ["get","head"],
    url: '/settings/video',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\VideoThemeController::video
* @see app/Http/Controllers/Settings/VideoThemeController.php:21
* @route '/settings/video'
*/
video.url = (options?: RouteQueryOptions) => {
    return video.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\VideoThemeController::video
* @see app/Http/Controllers/Settings/VideoThemeController.php:21
* @route '/settings/video'
*/
video.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: video.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\VideoThemeController::video
* @see app/Http/Controllers/Settings/VideoThemeController.php:21
* @route '/settings/video'
*/
video.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: video.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountController::claudeAccounts
* @see app/Http/Controllers/Settings/ClaudeAccountController.php:32
* @route '/settings/claude-accounts'
*/
export const claudeAccounts = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: claudeAccounts.url(options),
    method: 'get',
})

claudeAccounts.definition = {
    methods: ["get","head"],
    url: '/settings/claude-accounts',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountController::claudeAccounts
* @see app/Http/Controllers/Settings/ClaudeAccountController.php:32
* @route '/settings/claude-accounts'
*/
claudeAccounts.url = (options?: RouteQueryOptions) => {
    return claudeAccounts.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountController::claudeAccounts
* @see app/Http/Controllers/Settings/ClaudeAccountController.php:32
* @route '/settings/claude-accounts'
*/
claudeAccounts.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: claudeAccounts.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountController::claudeAccounts
* @see app/Http/Controllers/Settings/ClaudeAccountController.php:32
* @route '/settings/claude-accounts'
*/
claudeAccounts.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: claudeAccounts.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\DeviceController::devices
* @see app/Http/Controllers/Settings/DeviceController.php:17
* @route '/settings/devices'
*/
export const devices = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: devices.url(options),
    method: 'get',
})

devices.definition = {
    methods: ["get","head"],
    url: '/settings/devices',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\DeviceController::devices
* @see app/Http/Controllers/Settings/DeviceController.php:17
* @route '/settings/devices'
*/
devices.url = (options?: RouteQueryOptions) => {
    return devices.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\DeviceController::devices
* @see app/Http/Controllers/Settings/DeviceController.php:17
* @route '/settings/devices'
*/
devices.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: devices.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\DeviceController::devices
* @see app/Http/Controllers/Settings/DeviceController.php:17
* @route '/settings/devices'
*/
devices.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: devices.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::datasetLogins
* @see app/Http/Controllers/Settings/DatasetLoginController.php:17
* @route '/settings/dataset-logins'
*/
export const datasetLogins = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: datasetLogins.url(options),
    method: 'get',
})

datasetLogins.definition = {
    methods: ["get","head"],
    url: '/settings/dataset-logins',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::datasetLogins
* @see app/Http/Controllers/Settings/DatasetLoginController.php:17
* @route '/settings/dataset-logins'
*/
datasetLogins.url = (options?: RouteQueryOptions) => {
    return datasetLogins.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::datasetLogins
* @see app/Http/Controllers/Settings/DatasetLoginController.php:17
* @route '/settings/dataset-logins'
*/
datasetLogins.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: datasetLogins.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::datasetLogins
* @see app/Http/Controllers/Settings/DatasetLoginController.php:17
* @route '/settings/dataset-logins'
*/
datasetLogins.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: datasetLogins.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\LimitsController::limits
* @see app/Http/Controllers/Settings/LimitsController.php:18
* @route '/settings/limits'
*/
export const limits = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: limits.url(options),
    method: 'get',
})

limits.definition = {
    methods: ["get","head"],
    url: '/settings/limits',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\LimitsController::limits
* @see app/Http/Controllers/Settings/LimitsController.php:18
* @route '/settings/limits'
*/
limits.url = (options?: RouteQueryOptions) => {
    return limits.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\LimitsController::limits
* @see app/Http/Controllers/Settings/LimitsController.php:18
* @route '/settings/limits'
*/
limits.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: limits.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\LimitsController::limits
* @see app/Http/Controllers/Settings/LimitsController.php:18
* @route '/settings/limits'
*/
limits.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: limits.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::prReview
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:22
* @route '/settings/pr-review'
*/
export const prReview = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: prReview.url(options),
    method: 'get',
})

prReview.definition = {
    methods: ["get","head"],
    url: '/settings/pr-review',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::prReview
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:22
* @route '/settings/pr-review'
*/
prReview.url = (options?: RouteQueryOptions) => {
    return prReview.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::prReview
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:22
* @route '/settings/pr-review'
*/
prReview.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: prReview.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::prReview
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:22
* @route '/settings/pr-review'
*/
prReview.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: prReview.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\PeopleController::people
* @see app/Http/Controllers/Settings/PeopleController.php:17
* @route '/settings/people'
*/
export const people = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: people.url(options),
    method: 'get',
})

people.definition = {
    methods: ["get","head"],
    url: '/settings/people',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\PeopleController::people
* @see app/Http/Controllers/Settings/PeopleController.php:17
* @route '/settings/people'
*/
people.url = (options?: RouteQueryOptions) => {
    return people.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\PeopleController::people
* @see app/Http/Controllers/Settings/PeopleController.php:17
* @route '/settings/people'
*/
people.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: people.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\PeopleController::people
* @see app/Http/Controllers/Settings/PeopleController.php:17
* @route '/settings/people'
*/
people.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: people.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::onePassword
* @see app/Http/Controllers/Settings/OnePasswordController.php:21
* @route '/settings/1password'
*/
export const onePassword = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: onePassword.url(options),
    method: 'get',
})

onePassword.definition = {
    methods: ["get","head"],
    url: '/settings/1password',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::onePassword
* @see app/Http/Controllers/Settings/OnePasswordController.php:21
* @route '/settings/1password'
*/
onePassword.url = (options?: RouteQueryOptions) => {
    return onePassword.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::onePassword
* @see app/Http/Controllers/Settings/OnePasswordController.php:21
* @route '/settings/1password'
*/
onePassword.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: onePassword.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::onePassword
* @see app/Http/Controllers/Settings/OnePasswordController.php:21
* @route '/settings/1password'
*/
onePassword.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: onePassword.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\SshKeyController::sshKeys
* @see app/Http/Controllers/Settings/SshKeyController.php:24
* @route '/settings/ssh-keys'
*/
export const sshKeys = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: sshKeys.url(options),
    method: 'get',
})

sshKeys.definition = {
    methods: ["get","head"],
    url: '/settings/ssh-keys',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\SshKeyController::sshKeys
* @see app/Http/Controllers/Settings/SshKeyController.php:24
* @route '/settings/ssh-keys'
*/
sshKeys.url = (options?: RouteQueryOptions) => {
    return sshKeys.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\SshKeyController::sshKeys
* @see app/Http/Controllers/Settings/SshKeyController.php:24
* @route '/settings/ssh-keys'
*/
sshKeys.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: sshKeys.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\SshKeyController::sshKeys
* @see app/Http/Controllers/Settings/SshKeyController.php:24
* @route '/settings/ssh-keys'
*/
sshKeys.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: sshKeys.url(options),
    method: 'head',
})

const settings = {
    digest: Object.assign(digest, digest),
    automations: Object.assign(automations, automations),
    github: Object.assign(github, github),
    linear: Object.assign(linear, linearCc9558),
    agentsMd: Object.assign(agentsMd, agentsMd840cd9),
    writingStyle: Object.assign(writingStyle, writingStyle),
    look: Object.assign(look, lookCc2b06),
    notifications: Object.assign(notifications, notifications1ce82a),
    threadList: Object.assign(threadList, threadList),
    linearTicketList: Object.assign(linearTicketList, linearTicketList),
    lists: Object.assign(lists, lists),
    video: Object.assign(video, video6ca361),
    claudeAccounts: Object.assign(claudeAccounts, claudeAccounts97a877),
    devices: Object.assign(devices, devices95ecd0),
    datasetLogins: Object.assign(datasetLogins, datasetLogins5af6a9),
    limits: Object.assign(limits, limits826b1a),
    prReview: Object.assign(prReview, prReview3ef9f1),
    people: Object.assign(people, people9bdfa7),
    onePassword: Object.assign(onePassword, onePassword52554d),
    sshKeys: Object.assign(sshKeys, sshKeysBc2a90),
}

export default settings