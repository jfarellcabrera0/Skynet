pluginManagement {
    repositories {
        google()
        mavenCentral()
        gradlePluginPortal()
    }
}
dependencyResolutionManagement {
    repositoriesMode.set(RepositoriesMode.FAIL_ON_PROJECT_REPOS)
    repositories {
        google()
        mavenCentral()
    }
}

rootProject.name = "Skynet"

// core: pairing, API client, credential storage and shared UI.
// app: the production app (chat, voice, settings).
// lab: the test lab (the model lab's tabs on the phone).
include(":core", ":app", ":lab")
