import Mac from './Mac'
import App from './App'
import Cli from './Cli'

const Api = {
    Mac: Object.assign(Mac, Mac),
    App: Object.assign(App, App),
    Cli: Object.assign(Cli, Cli),
}

export default Api