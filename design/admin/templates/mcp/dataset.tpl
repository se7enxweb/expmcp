{* Setup > MCP > Dataset export (mcp/dataset): rule file, dry run, export in time slices, report, download.
   Input: $allow_export, $form_token, $rule_files (value, name, exists), $chosen, $web_slice, $keep_hours, $package_dir,
          $runs, $run (the shown run or false), $report (its lists or false), $error, $errors.
   Shows counts, attribute names, object ids and masked findings only: the report holds no content values. *}
{include uri='design:mcp/parts/header.tpl' view='dataset' title='Dataset export'|i18n( 'extension/mcp' )
         intro='Exports an anonymized dataset of this installation as a ZIP package: the content a rule file selects, with every attribute value replaced unless the rule file keeps it, plus classes, sections, states, languages and roles. The export only reads; it writes the package below the var directory. Start with a dry run: it selects and counts, and writes nothing.'|i18n( 'extension/mcp/dataset' )}

{if $error}<div class="exp-mcp-feedback is-bad" role="alert"><p>{$error|wash}</p>
    {if $errors}<ul class="exp-mcp-dataset-errors">{foreach $errors as $message}<li>{$message|wash}</li>{/foreach}</ul>{/if}
</div>{/if}

{if $allow_export|not}
<div class="exp-mcp-feedback is-warn"><p>{'The dataset export is off: [Dataset] AllowExport is not true in expmcp.ini.'|i18n( 'extension/mcp/dataset' )}</p></div>
{else}

{if $form_token|not}
<div class="exp-mcp-feedback is-warn"><p>{'The form token extension (ezformtoken) is not active, so nothing is run.'|i18n( 'extension/mcp' )}</p></div>
{/if}

<section class="exp-mcp-section" aria-labelledby="mcp-dataset-start">
    <h2 class="exp-mcp-h2" id="mcp-dataset-start">{'New export'|i18n( 'extension/mcp/dataset' )}</h2>
    {if $rule_files}
    <form method="post" action={'/mcp/dataset'|ezurl} class="exp-mcp-toolbar">
        <div class="exp-mcp-field">
            <label for="mcp-dataset-rules">{'Rule file'|i18n( 'extension/mcp/dataset' )}</label>
            <select id="mcp-dataset-rules" name="RuleFile">
                {foreach $rule_files as $file}<option value="{$file.value|wash}"{if eq( $file.value, $chosen )} selected="selected"{/if}{if $file.exists|not} disabled="disabled"{/if}>{$file.name|wash}{if $file.exists|not} ({'missing'|i18n( 'extension/mcp/dataset' )}){/if}</option>{/foreach}
            </select>
        </div>
        <div class="exp-mcp-field exp-mcp-dataset-actions">
            <button type="submit" class="exp-mcp-btn exp-mcp-btn-primary" name="DryRunButton" value="1">{'Dry run'|i18n( 'extension/mcp/dataset' )}</button>
            <button type="submit" class="exp-mcp-btn" name="StartButton" value="1">{'Export'|i18n( 'extension/mcp/dataset' )}</button>
        </div>
    </form>
    <p class="exp-mcp-meta exp-mcp-mt-8">{'Each request works for up to %seconds seconds; a longer run is continued with the Continue button. Packages are written to %dir and deleted after %hours hours.'|i18n( 'extension/mcp/dataset',, hash( '%seconds', $web_slice, '%dir', $package_dir, '%hours', $keep_hours ) )|wash}</p>
    <p class="exp-mcp-meta">{'A package with leak findings is never built from here. Dismiss a false positive in the rule file ([Anonymize] LeakAllow[], LeakAllowLocation[], LeakAllowEmailDomain[]); only an operator on the command line can override the scan.'|i18n( 'extension/mcp/dataset' )|wash}</p>
    {else}
    <p class="exp-mcp-empty">{'No rule file is configured. List the rule files the export may use in [Dataset] RuleFiles[] of expmcp.ini.'|i18n( 'extension/mcp/dataset' )}</p>
    {/if}
</section>

{if $run}
<section class="exp-mcp-section" aria-labelledby="mcp-dataset-run">
    <h2 class="exp-mcp-h2" id="mcp-dataset-run">{'Run %run'|i18n( 'extension/mcp/dataset',, hash( '%run', $run.run_id ) )|wash}
        {if $run.done|not}<span class="a4-badge is-warn">{'In progress'|i18n( 'extension/mcp/dataset' )}</span>
        {elseif eq( $run.result, 'ok' )}<span class="a4-badge is-ok">{'Package built'|i18n( 'extension/mcp/dataset' )}</span>
        {elseif eq( $run.result, 'dry-run' )}<span class="a4-badge is-ok">{'Dry run'|i18n( 'extension/mcp/dataset' )}</span>
        {elseif eq( $run.result, 'aborted' )}<span class="a4-badge is-bad">{'Aborted'|i18n( 'extension/mcp/dataset' )}</span>
        {else}<span class="a4-badge is-bad">{'Failed'|i18n( 'extension/mcp/dataset' )}</span>{/if}</h2>

    <dl class="exp-mcp-facts">
        <dt>{'Rule file'|i18n( 'extension/mcp/dataset' )}</dt><dd><code>{$run.rule_file|wash}</code></dd>
        <dt>{'Mode'|i18n( 'extension/mcp/dataset' )}</dt><dd>{if $run.dry_run}{'Dry run'|i18n( 'extension/mcp/dataset' )}{else}{'Export'|i18n( 'extension/mcp/dataset' )}{/if}{if $run.allow_findings}, {'leak findings allowed'|i18n( 'extension/mcp/dataset' )}{/if}</dd>
        <dt>{'Started from'|i18n( 'extension/mcp/dataset' )}</dt><dd>{$run.entry|wash}{if $run.siteaccess}, <code>{$run.siteaccess|wash}</code>{/if}</dd>
        <dt>{'Phase'|i18n( 'extension/mcp/dataset' )}</dt><dd>{$run.phase|wash} ({$run.progress.phase_index|wash} / {$run.progress.phases|wash})</dd>
        <dt>{'Last change'|i18n( 'extension/mcp/dataset' )}</dt><dd>{$run.updated|wash}</dd>
    </dl>

    {if $run.done|not}
    <progress class="exp-mcp-dataset-progress" max="100" value="{$run.progress.percent|wash}">{$run.progress.percent|wash}%</progress>
    <p class="exp-mcp-meta">{'%done of %total objects written, %percent% in all.'|i18n( 'extension/mcp/dataset',, hash( '%done', $run.progress.objects_done, '%total', $run.progress.objects_total, '%percent', $run.progress.percent ) )|wash}</p>
    <form method="post" action={concat( '/mcp/dataset/(run)/', $run.run_id )|ezurl} class="exp-mcp-toolbar is-plain">
        <input type="hidden" name="RunID" value="{$run.run_id|wash}" />
        <button type="submit" class="exp-mcp-btn exp-mcp-btn-primary" name="ContinueButton" value="1"{if $form_token|not} disabled="disabled"{/if}>{'Continue'|i18n( 'extension/mcp/dataset' )}</button>
    </form>
    {/if}

    {if is_set( $run.error )}<div class="exp-mcp-feedback is-bad exp-mcp-mt-10"><p>{$run.error|wash}</p></div>{/if}

    <ul class="exp-mcp-figures exp-mcp-mt-12">
        {foreach $run.counts as $name => $n}<li class="exp-mcp-figure"><strong>{$n|wash}</strong><span>{$name|wash}</span></li>{/foreach}
        <li class="exp-mcp-figure"><strong>{$run.estimate_label|wash}</strong><span>{'Estimated size'|i18n( 'extension/mcp/dataset' )}</span></li>
        <li class="exp-mcp-figure{if $run.summary.clear_text_attributes|gt( 0 )} is-warn{/if}"><strong>{$run.summary.clear_text_attributes|wash}</strong><span>{'Attributes in clear text'|i18n( 'extension/mcp/dataset' )}</span></li>
        <li class="exp-mcp-figure{if $run.summary.leak_findings|gt( 0 )} is-bad{/if}"><strong>{$run.summary.leak_findings|wash}</strong><span>{'Leak findings'|i18n( 'extension/mcp/dataset' )}</span></li>
        <li class="exp-mcp-figure"><strong>{$run.summary.cut_relations|wash}</strong><span>{'Cut relations'|i18n( 'extension/mcp/dataset' )}</span></li>
        <li class="exp-mcp-figure"><strong>{$run.summary.rejected_values|wash}</strong><span>{'Rejected values'|i18n( 'extension/mcp/dataset' )}</span></li>
    </ul>

    {if $run.package}
    <div class="exp-mcp-feedback{if $run.package.available} is-ok{else} is-warn{/if}">
        {if $run.package.available}
        <p><a class="exp-mcp-btn exp-mcp-btn-primary" href={concat( '/mcp/dataset/(download)/', $run.run_id )|ezurl}>{'Download %file'|i18n( 'extension/mcp/dataset',, hash( '%file', $run.package.file ) )|wash}</a>
           <span class="exp-mcp-meta">{$run.package_label|wash}, sha256 <code class="exp-mcp-dataset-hash">{$run.package.sha256|wash}</code></span></p>
        {else}
        <p>{'The package %file is no longer in the package directory.'|i18n( 'extension/mcp/dataset',, hash( '%file', $run.package.file ) )|wash}</p>
        {/if}
    </div>
    {/if}

    {if $report}
    {if $report.counts}
    <h3 class="exp-mcp-block-title" id="mcp-dataset-counts">{'Counts'|i18n( 'extension/mcp/dataset' )}</h3>
    <div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-dataset-counts">
    <table class="exp-mcp-table">
        <thead><tr><th scope="col">{'Count'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Value'|i18n( 'extension/mcp/dataset' )}</th></tr></thead>
        <tbody>{foreach $report.counts as $row}<tr><td><code>{$row.name|wash}</code></td><td class="exp-mcp-nowrap">{$row.value|wash}</td></tr>{/foreach}</tbody>
    </table>
    </div>
    {/if}

    <h3 class="exp-mcp-block-title" id="mcp-dataset-clear">{'Attributes exported in clear text'|i18n( 'extension/mcp/dataset' )}</h3>
    {if $report.clear_text_attributes.items}
    <div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-dataset-clear">
    <table class="exp-mcp-table">
        <thead><tr><th scope="col">{'Class'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Attribute'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Objects'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Reason'|i18n( 'extension/mcp/dataset' )}</th></tr></thead>
        <tbody>{foreach $report.clear_text_attributes.items as $row}<tr><td><code>{$row.class|wash}</code></td><td><code>{$row.attribute|wash}</code></td><td class="exp-mcp-nowrap">{$row.objects|wash}</td><td>{$row.reason|wash}</td></tr>{/foreach}</tbody>
    </table>
    </div>
    {if $report.clear_text_attributes.total|gt( $report.clear_text_attributes.items|count )}<p class="exp-mcp-meta exp-mcp-mt-4">{'Showing %shown of %total.'|i18n( 'extension/mcp/dataset',, hash( '%shown', $report.clear_text_attributes.items|count, '%total', $report.clear_text_attributes.total ) )|wash}</p>{/if}
    {else}
    <p class="exp-mcp-empty">{'None: every attribute value was replaced.'|i18n( 'extension/mcp/dataset' )}</p>
    {/if}

    <h3 class="exp-mcp-block-title" id="mcp-dataset-leaks">{'Leak findings'|i18n( 'extension/mcp/dataset' )}</h3>
    {if $report.leak_findings.items}
    <div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-dataset-leaks">
    <table class="exp-mcp-table">
        <thead><tr><th scope="col">{'Location'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Kind'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Masked'|i18n( 'extension/mcp/dataset' )}</th></tr></thead>
        <tbody>{foreach $report.leak_findings.items as $row}<tr><td><code>{$row.location|wash}</code></td><td>{$row.kind|wash}</td><td><code>{$row.masked|wash}</code></td></tr>{/foreach}</tbody>
    </table>
    </div>
    {if $report.leak_findings.total|gt( $report.leak_findings.items|count )}<p class="exp-mcp-meta exp-mcp-mt-4">{'Showing %shown of %total.'|i18n( 'extension/mcp/dataset',, hash( '%shown', $report.leak_findings.items|count, '%total', $report.leak_findings.total ) )|wash}</p>{/if}
    {else}
    <p class="exp-mcp-empty">{'No leak findings.'|i18n( 'extension/mcp/dataset' )}</p>
    {/if}

    {if $report.cut_relations.items}
    <h3 class="exp-mcp-block-title" id="mcp-dataset-cut">{'Cut relations'|i18n( 'extension/mcp/dataset' )}</h3>
    <div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-dataset-cut">
    <table class="exp-mcp-table">
        <thead><tr><th scope="col">{'From object'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'To object'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Reason'|i18n( 'extension/mcp/dataset' )}</th></tr></thead>
        <tbody>{foreach $report.cut_relations.items as $row}<tr><td class="exp-mcp-nowrap">{$row.from|wash}</td><td class="exp-mcp-nowrap">{$row.to|wash}</td><td>{$row.reason|wash}</td></tr>{/foreach}</tbody>
    </table>
    </div>
    {if $report.cut_relations.total|gt( $report.cut_relations.items|count )}<p class="exp-mcp-meta exp-mcp-mt-4">{'Showing %shown of %total.'|i18n( 'extension/mcp/dataset',, hash( '%shown', $report.cut_relations.items|count, '%total', $report.cut_relations.total ) )|wash}</p>{/if}
    {/if}

    {if $report.rejected_values.items}
    <h3 class="exp-mcp-block-title" id="mcp-dataset-rejected">{'Rejected values'|i18n( 'extension/mcp/dataset' )}</h3>
    <div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-dataset-rejected">
    <table class="exp-mcp-table">
        <thead><tr><th scope="col">{'Object'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Attribute'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Reason'|i18n( 'extension/mcp/dataset' )}</th></tr></thead>
        <tbody>{foreach $report.rejected_values.items as $row}<tr><td class="exp-mcp-nowrap">{$row.object|wash}</td><td><code>{$row.attribute|wash}</code></td><td>{$row.reason|wash}</td></tr>{/foreach}</tbody>
    </table>
    </div>
    {if $report.rejected_values.total|gt( $report.rejected_values.items|count )}<p class="exp-mcp-meta exp-mcp-mt-4">{'Showing %shown of %total.'|i18n( 'extension/mcp/dataset',, hash( '%shown', $report.rejected_values.items|count, '%total', $report.rejected_values.total ) )|wash}</p>{/if}
    {/if}

    {if $report.warnings.items}
    <h3 class="exp-mcp-block-title">{'Warnings'|i18n( 'extension/mcp/dataset' )}</h3>
    <ul class="exp-mcp-probe">
        {foreach $report.warnings.items as $row}<li class="is-stderr"><strong>{$row.code|wash}</strong>{if $row.count|gt( 1 )} ({$row.count|wash}&times;){/if}: {$row.message|wash}</li>{/foreach}
    </ul>
    {if $report.warnings.total|gt( $report.warnings.items|count )}<p class="exp-mcp-meta exp-mcp-mt-4">{'Showing %shown of %total.'|i18n( 'extension/mcp/dataset',, hash( '%shown', $report.warnings.items|count, '%total', $report.warnings.total ) )|wash}</p>{/if}
    {/if}
    {/if}
</section>
{/if}

<section class="exp-mcp-section" aria-labelledby="mcp-dataset-runs">
    <h2 class="exp-mcp-h2" id="mcp-dataset-runs">{'Recent runs'|i18n( 'extension/mcp/dataset' )}</h2>
    {if $runs}
    <div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-dataset-runs">
    <table class="exp-mcp-table">
        <thead><tr><th scope="col">{'Run'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Rule file'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Status'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Objects'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Last change'|i18n( 'extension/mcp/dataset' )}</th><th scope="col">{'Package'|i18n( 'extension/mcp/dataset' )}</th></tr></thead>
        <tbody>
        {foreach $runs as $row}
        <tr>
            <td class="exp-mcp-nowrap"><a href={concat( '/mcp/dataset/(run)/', $row.run_id )|ezurl}{if and( $run, eq( $row.run_id, $run.run_id ) )} aria-current="page"{/if}><code>{$row.run_id|wash}</code></a></td>
            <td><code>{$row.rule_file|wash}</code></td>
            <td>{if $row.done|not}{'In progress'|i18n( 'extension/mcp/dataset' )} ({$row.progress.percent|wash}%)
                {elseif eq( $row.result, 'ok' )}{'Package built'|i18n( 'extension/mcp/dataset' )}
                {elseif eq( $row.result, 'dry-run' )}{'Dry run'|i18n( 'extension/mcp/dataset' )}
                {elseif eq( $row.result, 'aborted' )}{'Aborted'|i18n( 'extension/mcp/dataset' )}
                {else}{'Failed'|i18n( 'extension/mcp/dataset' )}{/if}</td>
            <td class="exp-mcp-nowrap">{$row.progress.objects_total|wash}</td>
            <td class="exp-mcp-nowrap">{$row.updated|wash}</td>
            <td>{if and( $row.package, $row.package.available )}<a href={concat( '/mcp/dataset/(download)/', $row.run_id )|ezurl}>{'Download'|i18n( 'extension/mcp/dataset' )}</a> <span class="exp-mcp-meta">{$row.package_label|wash}</span>{else}-{/if}</td>
        </tr>
        {/foreach}
        </tbody>
    </table>
    </div>
    {else}
    <p class="exp-mcp-empty">{'No export has been run yet.'|i18n( 'extension/mcp/dataset' )}</p>
    {/if}
</section>

{/if}

{include uri='design:mcp/parts/footer.tpl'}
