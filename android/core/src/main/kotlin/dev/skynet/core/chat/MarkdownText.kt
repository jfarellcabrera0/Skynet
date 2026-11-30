package dev.skynet.core.chat

import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.text.method.LinkMovementMethod
import android.widget.TextView
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.toArgb
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.viewinterop.AndroidView
import dev.skynet.core.R
import io.noties.markwon.AbstractMarkwonPlugin
import io.noties.markwon.Markwon
import io.noties.markwon.MarkwonConfiguration
import io.noties.markwon.ext.strikethrough.StrikethroughPlugin
import io.noties.markwon.ext.tables.TablePlugin
import io.noties.markwon.linkify.LinkifyPlugin

/**
 * Assistant replies as Markdown. Markwon turns Markdown into text spans; it
 * has no HTML plugin here, so HTML in a reply shows as text and nothing runs.
 *
 * Replies can quote email or web content, so a link may be planted by a
 * third party. Tapping one never opens it directly: the full address is shown
 * first, and only http and https links can be opened (no intent:, app deep
 * links or skynet:// pairing links).
 */
@Composable
fun MarkdownText(markdown: String, modifier: Modifier = Modifier) {
    val context = LocalContext.current
    var pendingLink by remember { mutableStateOf<String?>(null) }
    val onLink by rememberUpdatedState<(String) -> Unit> { pendingLink = it }

    val markwon = remember(context) {
        Markwon.builder(context)
            .usePlugin(StrikethroughPlugin.create())
            .usePlugin(TablePlugin.create(context))
            .usePlugin(LinkifyPlugin.create())
            .usePlugin(object : AbstractMarkwonPlugin() {
                override fun configureConfiguration(builder: MarkwonConfiguration.Builder) {
                    builder.linkResolver { _, link -> onLink(link) }
                }
            })
            .build()
    }
    val color = LocalContentColor.current.toArgb()
    val linkColor = MaterialTheme.colorScheme.primary.toArgb()
    val textSize = MaterialTheme.typography.bodyLarge.fontSize.value

    AndroidView(
        modifier = modifier,
        factory = { ctx ->
            TextView(ctx).apply {
                movementMethod = LinkMovementMethod.getInstance()
                setTextIsSelectable(true)
            }
        },
        update = { view ->
            view.setTextColor(color)
            view.setLinkTextColor(linkColor)
            view.textSize = textSize
            markwon.setMarkdown(view, markdown)
        },
    )

    pendingLink?.let { link ->
        val openable = isWebLink(link)
        AlertDialog(
            onDismissRequest = { pendingLink = null },
            title = { Text(stringResource(if (openable) R.string.link_open_title else R.string.link_blocked_title)) },
            text = { Text(link) },
            confirmButton = {
                if (openable) {
                    TextButton(onClick = {
                        pendingLink = null
                        val intent = Intent(Intent.ACTION_VIEW, Uri.parse(link)).addCategory(Intent.CATEGORY_BROWSABLE)
                        try {
                            context.startActivity(intent)
                        } catch (_: ActivityNotFoundException) {
                            // No browser installed: nothing to open it with.
                        }
                    }) { Text(stringResource(R.string.link_open)) }
                }
            },
            dismissButton = {
                TextButton(onClick = { pendingLink = null }) { Text(stringResource(R.string.cancel)) }
            },
        )
    }
}

/** Only plain web links may leave the app. */
internal fun isWebLink(link: String): Boolean {
    val scheme = link.substringBefore(':', missingDelimiterValue = "").lowercase()
    return (scheme == "http" || scheme == "https") && link.length > scheme.length + 3
}
