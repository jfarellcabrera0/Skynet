package dev.skynet.lab

import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.PrimaryScrollableTabRow
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Tab
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import dev.skynet.core.net.Scopes
import dev.skynet.core.session.SessionState
import dev.skynet.core.session.SessionViewModel
import dev.skynet.core.ui.ConnectionCard
import dev.skynet.core.ui.PairingScreen
import dev.skynet.core.ui.SkynetTheme

/** The test lab: the PC model lab's tabs on the phone. Needs a device paired with --lab. */
class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        setContent {
            SkynetTheme {
                val session: SessionViewModel = viewModel(factory = SessionViewModel.factory(application, Scopes.LAB))
                val state by session.state.collectAsStateWithLifecycle()

                when (val current = state) {
                    is SessionState.Unpaired -> Scaffold { padding ->
                        PairingScreen(
                            appName = stringResource(R.string.app_name),
                            state = current,
                            forLab = true,
                            onPair = session::pair,
                            modifier = Modifier.padding(padding),
                        )
                    }
                    is SessionState.Paired -> Lab(current, onRefresh = session::refresh, onUnpair = session::unpair)
                }
            }
        }
    }
}

/** Same tabs, same order as tools/model-lab. Tab names are the lab's own. */
private val LAB_TABS = listOf("Chat", "Tools", "Brain", "STT", "TTS", "Decision", "Pipeline")

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun Lab(state: SessionState.Paired, onRefresh: () -> Unit, onUnpair: () -> Unit) {
    val tabs = LAB_TABS + stringResource(R.string.tab_connection)
    var selected by rememberSaveable { mutableIntStateOf(tabs.lastIndex) }

    Scaffold { padding ->
        Column(Modifier.fillMaxSize().padding(padding)) {
            PrimaryScrollableTabRow(selectedTabIndex = selected, edgePadding = 8.dp) {
                tabs.forEachIndexed { index, title ->
                    Tab(selected = selected == index, onClick = { selected = index }, text = { Text(title) })
                }
            }
            if (selected == tabs.lastIndex) {
                Column(Modifier.padding(16.dp)) {
                    ConnectionCard(state, onRefresh = onRefresh, onUnpair = onUnpair)
                }
            } else {
                Box(Modifier.fillMaxSize().padding(24.dp), contentAlignment = Alignment.Center) {
                    Text(stringResource(R.string.tab_coming), style = MaterialTheme.typography.bodyLarge)
                }
            }
        }
    }
}
