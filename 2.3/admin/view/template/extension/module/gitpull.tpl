<?php echo $header; ?><?php echo $column_left; ?>
<div id="content">
<style>
.gitpull-actions .help-block { margin: 6px 0 0; }
.gitpull-actions .btn { white-space: normal; max-width: 100%; text-align: left; }
.gitpull-state td { word-break: break-word; }
.gitpull-state td:first-child { width: 260px; }
.gitpull-state pre,
.gitpull-output { margin: 0; white-space: pre-wrap; word-break: break-word; }
.gitpull-output { max-height: 600px; overflow: auto; }
@media (max-width: 767px) {
  .gitpull-state { table-layout: fixed; }
  .gitpull-state td:first-child { width: 45%; }
  .gitpull-state td:last-child { width: 55%; }
  .gitpull-actions .form-inline .form-control,
  .gitpull-actions .form-inline .btn { width: 100%; margin-bottom: 6px; }
  .gitpull-actions .form-inline .btn { margin-left: 0; }
}
</style>
  <div class="page-header">
    <div class="container-fluid">
      <div class="pull-right"><a href="<?php echo $refresh; ?>" class="btn btn-info" data-toggle="tooltip" title="<?php echo $button_refresh; ?>"><i class="fa fa-refresh"></i></a> <a href="<?php echo $modification; ?>" class="btn btn-default"><i class="fa fa-wrench"></i> <?php echo $button_modification; ?></a></div>
      <h1><?php echo $heading_title; ?></h1>
      <ul class="breadcrumb">
        <?php foreach ($breadcrumbs as $breadcrumb) { ?>
        <li><a href="<?php echo $breadcrumb['href']; ?>"><?php echo $breadcrumb['text']; ?></a></li>
        <?php } ?>
      </ul>
    </div>
  </div>
  <div class="container-fluid">
    <?php if ($error_warning) { ?>
    <div class="alert alert-danger alert-dismissible"><i class="fa fa-exclamation-circle"></i> <?php echo $error_warning; ?>
      <button type="button" class="close" data-dismiss="alert">&times;</button>
    </div>
    <?php } ?>
    <?php if ($success) { ?>
    <div class="alert alert-success alert-dismissible"><i class="fa fa-check-circle"></i> <?php echo $success; ?>
      <button type="button" class="close" data-dismiss="alert">&times;</button>
    </div>
    <?php } ?>
    <div class="panel panel-default">
      <div class="panel-heading">
        <h3 class="panel-title"><i class="fa fa-github"></i> <?php echo $text_panel_state; ?></h3>
      </div>
      <div class="panel-body">
        <table class="table table-condensed gitpull-state">
          <tr><td><?php echo $text_branch_current; ?></td><td><?php echo htmlspecialchars($branch, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td></tr>
          <tr><td><?php echo $text_commit; ?></td><td><?php echo htmlspecialchars($commit, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td></tr>
          <tr><td><?php echo $text_behind; ?></td><td><?php echo $behind; ?></td></tr>
          <tr><td><?php echo $text_changes; ?></td>
            <td><?php if ($changes) { ?>
<pre><?php foreach ($changes as $change) { echo htmlspecialchars($change, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); echo "\n"; } ?></pre>
            <?php } else { echo $text_no_changes; } ?></td>
          </tr>
          <tr><td><?php echo $text_stashes; ?></td><td><?php echo $stashes; ?></td></tr>
          <tr><td><?php echo $text_php_user; ?></td><td><?php echo htmlspecialchars($php_user, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td></tr>
        </table>
        <p style="margin: 0;"><b><?php echo $text_view; ?>:</b>
          <?php foreach ($show as $item) { ?>
          <a href="<?php echo $item['href']; ?>" class="btn btn-default btn-sm"><?php echo $item['name']; ?></a>
          <?php } ?>
        </p>
      </div>
    </div>
    <?php if ($output) { ?>
    <div class="panel panel-default">
      <div class="panel-heading">
        <h3 class="panel-title"><i class="fa fa-terminal"></i> <?php echo $output_title; ?></h3>
      </div>
      <div class="panel-body"><pre class="gitpull-output"><?php echo htmlspecialchars($output, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></pre></div>
    </div>
    <?php } ?>
    <div class="panel panel-default">
      <div class="panel-heading">
        <h3 class="panel-title"><i class="fa fa-download"></i> <?php echo $text_panel_update; ?></h3>
      </div>
      <div class="panel-body">
        <table class="table table-bordered gitpull-actions">
          <tbody>
            <tr>
              <td>
                <form action="<?php echo $pull; ?>" method="post">
                  <button type="submit" class="btn btn-primary"<?php if ($changes) { echo ' disabled'; } ?>><i class="fa fa-download"></i> <?php echo $button_pull; ?></button>
                </form>
                <div class="help-block"><?php echo $help_pull; ?></div>
              </td>
            </tr>
            <?php if ($changes) { ?>
            <tr>
              <td>
                <form action="<?php echo $discard; ?>" method="post" onsubmit='return confirm(<?php echo json_encode($text_confirm_discard, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);'>
                  <button type="submit" class="btn btn-danger"><i class="fa fa-undo"></i> <?php echo $button_discard; ?></button>
                </form>
                <div class="help-block"><?php echo $help_discard; ?></div>
              </td>
            </tr>
            <tr>
              <td>
                <form action="<?php echo $revert; ?>" method="post" class="form-inline" onsubmit='return confirm(<?php echo json_encode($text_confirm_revert, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);'>
                  <select name="file" class="form-control" required>
                    <option value=""><?php echo $text_select_file; ?></option>
                    <?php foreach ($changed_files as $file) { ?>
                    <option value="<?php echo htmlspecialchars($file, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"><?php echo htmlspecialchars($file, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></option>
                    <?php } ?>
                  </select>
                  <button type="submit" class="btn btn-warning"><i class="fa fa-file-o"></i> <?php echo $button_revert; ?></button>
                </form>
                <div class="help-block"><?php echo $help_revert; ?></div>
              </td>
            </tr>
            <tr>
              <td>
                <form action="<?php echo $keep; ?>" method="post" onsubmit='return confirm(<?php echo json_encode($text_confirm_keep, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);'>
                  <button type="submit" class="btn btn-success"><i class="fa fa-upload"></i> <?php echo $button_keep; ?></button>
                </form>
                <div class="help-block"><?php echo $help_keep; ?></div>
              </td>
            </tr>
            <?php } ?>
            <?php if ($stashes) { ?>
            <tr>
              <td>
                <form action="<?php echo $stash_pop; ?>" method="post" onsubmit='return confirm(<?php echo json_encode($text_confirm_stash_pop, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);'>
                  <button type="submit" class="btn btn-default"><i class="fa fa-reply"></i> <?php echo $button_stash_pop; ?></button>
                </form>
                <div class="help-block"><?php echo $help_stash_pop; ?></div>
              </td>
            </tr>
            <?php } ?>
            <?php if ($rollback) { ?>
            <tr>
              <td>
                <form action="<?php echo $reset; ?>" method="post" onsubmit='return confirm(<?php echo json_encode($text_confirm_rollback, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);'>
                  <button type="submit" class="btn btn-warning"><i class="fa fa-history"></i> <?php echo $button_rollback; ?></button>
                </form>
                <div class="help-block"><?php echo $help_rollback; ?></div>
              </td>
            </tr>
            <?php } ?>
            <?php if ($branches) { ?>
            <tr>
              <td>
                <form action="<?php echo $checkout; ?>" method="post" class="form-inline" onsubmit='return confirm(<?php echo json_encode($text_confirm_checkout, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);'>
                  <select name="branch" class="form-control">
                    <?php foreach ($branches as $item) { ?>
                    <option value="<?php echo htmlspecialchars($item, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"<?php if ($item == $branch) { echo ' selected="selected"'; } ?>><?php echo htmlspecialchars($item, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></option>
                    <?php } ?>
                  </select>
                  <button type="submit" class="btn btn-default"<?php if ($changes) { echo ' disabled'; } ?>><i class="fa fa-code-fork"></i> <?php echo $button_checkout; ?></button>
                </form>
                <div class="help-block"><?php echo $help_checkout; ?></div>
              </td>
            </tr>
            <?php } ?>
            <tr>
              <td>
                <a href="<?php echo $refresh; ?>" class="btn btn-info"><i class="fa fa-refresh"></i> <?php echo $button_refresh; ?></a>
                <div class="help-block"><?php echo $help_refresh; ?></div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
    <div class="panel panel-default">
      <div class="panel-heading">
        <h3 class="panel-title"><i class="fa fa-wrench"></i> <?php echo $text_panel_service; ?></h3>
      </div>
      <div class="panel-body">
        <table class="table table-bordered gitpull-actions">
          <tbody>
            <tr>
              <td>
                <a href="<?php echo $owner_check; ?>" class="btn btn-default"><i class="fa fa-search"></i> <?php echo $button_owner_check; ?></a>
                <div class="help-block"><?php echo $help_owner_check; ?></div>
              </td>
            </tr>
            <tr>
              <td>
                <form action="<?php echo $owner_fix; ?>" method="post" onsubmit='return confirm(<?php echo json_encode($text_confirm_owner, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);'>
                  <button type="submit" class="btn btn-warning"><i class="fa fa-user"></i> <?php echo $button_owner_fix; ?></button>
                </form>
                <div class="help-block"><?php echo $help_owner_fix; ?></div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
<?php echo $footer; ?>
