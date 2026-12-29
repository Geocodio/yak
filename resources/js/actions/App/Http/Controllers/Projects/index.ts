import ProjectController from './ProjectController'
import ProjectLinearController from './ProjectLinearController'
import ThreadProjectController from './ThreadProjectController'
import ProjectStateController from './ProjectStateController'
import ProjectRoadmapController from './ProjectRoadmapController'
import ProjectFileController from './ProjectFileController'
import ProjectDecisionController from './ProjectDecisionController'

const Projects = {
    ProjectController: Object.assign(ProjectController, ProjectController),
    ProjectLinearController: Object.assign(ProjectLinearController, ProjectLinearController),
    ThreadProjectController: Object.assign(ThreadProjectController, ThreadProjectController),
    ProjectStateController: Object.assign(ProjectStateController, ProjectStateController),
    ProjectRoadmapController: Object.assign(ProjectRoadmapController, ProjectRoadmapController),
    ProjectFileController: Object.assign(ProjectFileController, ProjectFileController),
    ProjectDecisionController: Object.assign(ProjectDecisionController, ProjectDecisionController),
}

export default Projects