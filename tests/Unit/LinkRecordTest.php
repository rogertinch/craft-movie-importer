<?php

use tinch\movieimporter\records\LinkRecord;

it('uses the prefixed plugin table name', function () {
    expect(LinkRecord::tableName())->toBe('{{%movieimporter_links}}');
});

it('defines both link types', function () {
    expect(LinkRecord::TYPE_MOVIE)->toBe('movie');
    expect(LinkRecord::TYPE_PERSON)->toBe('person');
});
