<?php

use WPDM\__\__;

if(!defined("ABSPATH")) die("Shit happens!");

// Tab and button labels (and the title) may carry icon markup: <i> icons and inline SVG.
// They are filtered to that markup instead of escaped; links, classes and attributes are escaped.
$header_allowed_html = wp_kses_allowed_html( 'post' );
$header_allowed_html['svg'] = array_fill_keys( [ 'xmlns', 'class', 'width', 'height', 'viewbox', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'aria-hidden', 'role', 'focusable', 'style' ], true );
$header_svg_shape = array_fill_keys( [ 'class', 'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'width', 'height', 'points', 'transform', 'opacity', 'fill', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin' ], true );
foreach ( [ 'g', 'path', 'circle', 'line', 'polyline', 'polygon', 'rect', 'ellipse' ] as $header_svg_tag ) {
    $header_allowed_html[ $header_svg_tag ] = $header_svg_shape;
}
$header_attrs = function ( $attrs ) {
    $html = '';
    foreach ( (array) $attrs as $key => $value ) {
        $html .= preg_replace( '/[^a-zA-Z0-9_\-:.]/', '', (string) $key ) . "='" . esc_attr( $value ) . "' ";
    }
    return $html;
};
?>
<div id="wpdm-admin-page-header">
    <div id="wpdm-admin-main-header" class="<?=esc_attr( (string) wpdm_valueof($params, 'class') )?>">
        <div class="media">
            <div class="pull-right">
                <?php
                foreach($actions as $action){

                    $class = esc_attr( (string) __::valueof($action, 'class', ['default' => 'primary btn-simple']) );

                    $attrs = isset($action['attrs']) ? $header_attrs($action['attrs']) : '';
                    $name  = wp_kses( (string) ( $action['name'] ?? '' ), $header_allowed_html );

                    if(wpdm_valueof($action, 'link')) {
                        $link = wpdm_valueof($action, 'link');
                        if(!substr_count($link, '#'))
                            $link = admin_url($link);
                        echo "<a class='btn btn-{$class} btn-sm' href='" . esc_url( $link ) . "' {$attrs}>{$name}</a> ";
                    }

                    if(wpdm_valueof($action, 'type') === 'submit') {
                        echo "<button type='submit' class='btn btn-{$class}' {$attrs}>{$name}</button> ";
                    }

                    if(wpdm_valueof($action, 'type') === 'button') {

                        echo "<button type='button' class='btn btn-{$class}' {$attrs}>{$name}</button> ";
                    }
                }
                ?>
            </div>
            <div class="media-body">
                <div class="media">
                    <div class="media-body">
                        <h3>
                           <?= __::is_url($icon) ? "<img src='" . esc_url( $icon ) . "' />" : "<i class='fa fa-" . esc_attr( $icon ) . "'></i>" ?> <?= wp_kses( (string) $title, $header_allowed_html ); ?>
                        </h3>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php if(is_array($menus) && count($menus) > 0){ ?>
    <div id="wpdm-admin-sub-header" class="text-center">
            <ul class="nav nav-pills nav-wrapper-tabs" id="wpdm-page-header-tabs">

                <?php
                foreach($menus as $menu){
                    $attrs = isset($menu['attrs']) ? $header_attrs($menu['attrs']) : '';
                    $link_endpoint = wpdm_valueof($menu, 'link');
                    $link = !preg_match("/#(.*)/", $link_endpoint, $result) ? admin_url($link_endpoint) : $link_endpoint;
                    $active = wpdm_valueof($menu, 'active') ? 'active' : '';
                    $name = wp_kses( (string) ( $menu['name'] ?? '' ), $header_allowed_html );
                    echo "<li><a class='nav-link {$active}' href='" . esc_url( $link ) . "' {$attrs}>{$name}</a><span></span></li>";
                }
                ?>
            </ul>
    </div>
    <?php } ?>


</div>
