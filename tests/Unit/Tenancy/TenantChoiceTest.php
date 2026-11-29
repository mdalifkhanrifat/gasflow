<?php

/**
 * The tenancy choice kept in the Laravel session.
 */

use App\Services\Tenancy\TenantChoice;

describe('a tenancy choice', function () {
    it('ends a staff switch when the user works in an organization through a membership', function () {
        // Arrange
        $choice = TenantChoice::platformSwitch(5, '01jdx8m0000000000000000000');

        // Act
        $member = $choice->inOrganization(5);

        // Assert
        expect($member->isPlatformSwitch())->toBeFalse();
    });

    it('keeps its building in the same organization', function () {
        // Arrange
        $choice = new TenantChoice(5, 9);

        // Act
        $same = $choice->inOrganization(5);

        // Assert
        expect($same->buildingId)->toBe(9);
    });

    it('keeps a staff switch when a building is chosen', function () {
        // Arrange
        $choice = TenantChoice::platformSwitch(5, '01jdx8m0000000000000000000');

        // Act
        $inBuilding = $choice->inBuilding(9);

        // Assert
        expect($inBuilding->switchedInto)->toBe('01jdx8m0000000000000000000');
    });
});
