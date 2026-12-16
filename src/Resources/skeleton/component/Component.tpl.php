<?php echo "<?php\n"; ?>

namespace <?php echo $namespace; ?>;

<?php echo $use_statements; ?>
<?php if ($timestamped) { ?>#[Cwa\Timestamped]
<?php } ?>
<?php if ($publishable) { ?>#[Cwa\Publishable]
<?php } ?>
<?php if ($uploadable) { ?>#[Cwa\Uploadable]
<?php } ?>#[ApiResource(mercure: true)]
#[ORM\Entity]
class <?php echo $class_name; ?> extends AbstractComponent
{
<?php if ($timestamped) { ?>    use TimestampedTrait;
<?php } ?>
<?php if ($publishable) { ?>    use PublishableTrait;
<?php } ?>
<?php if ($uploadable) { ?>    use UploadableTrait;

    #[Cwa\UploadableField(adapter: 'local')]
    public ?File $file = null;
<?php } ?>
}
