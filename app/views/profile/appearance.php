<?php
?>
<div class="tab-panel <?php echo $activeTab === 'appearance' ? '' : 'is-hidden'; ?>" data-tab-panel="appearance" role="tabpanel">
  <div class="columns is-multiline">
    <div class="column is-12">
      <div class="box">
        <h2 class="title is-5">Appearance</h2>
        <div class="field">
          <label class="label" for="appearance_theme">Theme</label>
          <div class="control">
            <div class="select">
              <select id="appearance_theme" name="appearance_theme" data-appearance-theme>
                <option value="system">System</option>
                <option value="light">Light</option>
                <option value="dark">Dark</option>
              </select>
            </div>
          </div>
          <p class="help">Choose a theme preference for this browser.</p>
        </div>
        <h3 class="title is-6">Venue fit colors</h3>
        <p class="help mb-3">These colors are saved in this browser and used for venue ratings and map pins.</p>
        <div class="field">
          <label class="label" for="appearance_rating_a">Fits good</label>
          <div class="control"><input id="appearance_rating_a" type="color" value="#21b358" data-appearance-rating-color="a"></div>
        </div>
        <div class="field">
          <label class="label" for="appearance_rating_b">Fits partially</label>
          <div class="control"><input id="appearance_rating_b" type="color" value="#f4d03f" data-appearance-rating-color="b"></div>
        </div>
        <div class="field">
          <label class="label" for="appearance_rating_c">Does not fit</label>
          <div class="control"><input id="appearance_rating_c" type="color" value="#f29d38" data-appearance-rating-color="c"></div>
        </div>
      </div>
    </div>
  </div>
</div>
